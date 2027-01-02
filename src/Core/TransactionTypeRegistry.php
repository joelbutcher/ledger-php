<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Contracts\TransactionTypePackage;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use Psl;
use Psl\Exception\InvariantViolationException;
use Psl\Iter;
use Psl\Json;
use Psl\Json\Exception\EncodeException;
use Psl\Regex;
use Psl\Str;
use Psl\Type;
use Throwable;
use UnitEnum;

/**
 * The registry the ledger records against and replay reads through: which
 * {@see TransactionType} each wire name means, which {@see TransactionCodec}
 * stores its facts, and which types are retired.
 *
 * The ledger ships no types. Packages register theirs with
 * {@see registerPackage()}, and applications register theirs with
 * {@see registerApplication()}, once, at boot, before anything records or
 * replays a fact of those types.
 *
 * A wire name is written into stored events forever, so every way of getting the
 * mapping wrong fails when it is registered rather than surfacing as an
 * unreadable stream months later:
 *
 * 1. every name is lower_snake_case (`/^[a-z]+(_[a-z]+)*\z/`);
 * 2. package names never start with {@see APPLICATION_PREFIX}, and application
 *    names always do, so the two can never collide;
 * 3. no one may register a name any package has retired;
 * 4. one type maps to one name, and one name to one type. A type is a class, or a case of an enum;
 * 5. a type registered again names the same codec class it was registered with.
 *
 * Retiring a type stops new facts of it from being recorded. It does not stop
 * replay: facts already stored under it are read through its package's codec, as
 * they were before, so retiring a type never makes a ledger unreadable.
 *
 * Registration only adds. Registering the same type under the same name again,
 * or the same package again, changes nothing, so a boot that runs twice is
 * harmless and a name that could be read back once in a process can always be
 * read back as the same type.
 *
 * It guards the write side as well as the read side: {@see assertRecordable()}
 * confirms a fact would replay as itself, and that its codec can store it and
 * read it back, before anything is recorded.
 *
 * Unless told otherwise, EventSauce rebuilds events through a static
 * `fromPayload()`, so the registry replay reads through has to be reachable from
 * there: that is {@see global()}. A ledger can have a registry of its own instead,
 * built with {@see empty()} and the `with…()` methods, which never touch the global
 * one. Pass it to the ledger's repository and to its payload serializer.
 */
final class TransactionTypeRegistry
{
    /**
     * The prefix every application wire name starts with, and no package wire
     * name may.
     */
    public const string APPLICATION_PREFIX = 'x_';

    /** Who {@see ownerOf()} reports for a name registered through {@see withApplication()}. */
    private const string APPLICATION_OWNER = 'application';

    /**
     * Anchored with `\z`, not `$`: in PCRE `$` also matches before a final
     * newline, so `"fee\n"` would pass and become a permanent identifier that
     * never equals `fee`.
     */
    private const string NAME_PATTERN = '/^[a-z]+(_[a-z]+)*\z/';

    private static ?self $global = null;

    /**
     * @param array<non-empty-string, TransactionType>  $types   wire name => type, retired ones included
     * @param array<non-empty-string, TransactionCodec> $codecs  wire name => codec
     * @param array<non-empty-string, non-empty-string> $owners  wire name => who registered or retired it
     * @param array<non-empty-string, non-empty-string> $retired wire name => the package that retired it
     */
    private function __construct(
        private readonly array $types,
        private readonly array $codecs,
        private readonly array $owners,
        private readonly array $retired,
    ) {}

    /**
     * The process-wide registry: empty until something registers into it.
     */
    public static function global(): self
    {
        return self::$global ??= self::empty();
    }

    /**
     * Add a package's types, codec and retired types to {@see global()}.
     *
     * @throws InvariantViolationException when the package cannot be added (see {@see withPackage()}) (programmer error)
     */
    public static function registerPackage(TransactionTypePackage $package): void
    {
        self::$global = self::global()->withPackage($package);
    }

    /**
     * Add your application's own types to {@see global()}, stored by `$codec`.
     *
     * @throws InvariantViolationException when a type cannot be added (see {@see withApplication()}) (programmer error)
     */
    public static function registerApplication(TransactionCodec $codec, TransactionType ...$types): void
    {
        self::$global = self::global()->withApplication($codec, ...$types);
    }

    /**
     * A registry holding nothing, for a ledger or a test that must not share {@see global()}.
     */
    public static function empty(): self
    {
        return new self([], [], [], []);
    }

    /**
     * A registry holding this one's names plus the package's.
     *
     * @throws InvariantViolationException on a malformed name, a name starting with {@see APPLICATION_PREFIX}, a
     *     retired name, a name registered to another type, a type registered under another name, a type already
     *     registered with another codec, or a retired type whose name is already registered (programmer error)
     */
    public function withPackage(TransactionTypePackage $package): self
    {
        return $this->adding($package->name(), $package->codec(), $package->types(), $package->retired(), false);
    }

    /**
     * A registry holding this one's names plus these application types, each
     * stored by `$codec`. Every wire name must start with
     * {@see APPLICATION_PREFIX}.
     *
     * @throws InvariantViolationException on a malformed name, a name without the prefix, a retired name, a name
     *     registered to another type, a type registered under another name, or a type already registered with
     *     another codec (programmer error)
     */
    public function withApplication(TransactionCodec $codec, TransactionType ...$types): self
    {
        return $this->adding(self::APPLICATION_OWNER, $codec, $types, [], true);
    }

    /**
     * The type a stored wire name means, retired or not.
     *
     * @throws UnsupportedTransactionType when nothing registers the name (programmer error)
     */
    public function named(string $wireName): TransactionType
    {
        return $this->types[$wireName] ?? throw UnsupportedTransactionType::unknownWireName($wireName);
    }

    /**
     * The wire name a fact of this type is stored under, returned only once the
     * registry confirms that {@see named()} resolves it back to this type.
     * A retired type still has one: whether it may be recorded is
     * {@see assertRecordable()}'s question.
     *
     * Encoding must ask this rather than read {@see TransactionType::wireName()}
     * directly: the round trip is only safe if the write is checked against the
     * same registry the read uses.
     *
     * @return non-empty-string
     *
     * @throws UnsupportedTransactionType when the name is unregistered or registered to another type (programmer error)
     */
    public function wireNameOf(TransactionType $type): string
    {
        $wireName = $type->wireName();
        $registered = $this->types[$wireName] ?? throw UnsupportedTransactionType::unregisteredType(
            self::identify($type),
            $wireName,
        );

        if (self::identify($registered) !== self::identify($type)) {
            throw UnsupportedTransactionType::wireNameClaimedByAnotherType(
                self::identify($type),
                $wireName,
                self::identify($registered),
            );
        }

        return $wireName;
    }

    /**
     * Who holds a wire name: the name of the package that registered or retired
     * it, `application` for a name registered through
     * {@see registerApplication()}, or null when nothing holds it.
     */
    public function ownerOf(string $wireName): ?string
    {
        return $this->owners[$wireName] ?? null;
    }

    /**
     * Confirms the fact can be recorded: its type is not retired and replays as
     * itself, the codec registered for its wire name supports it, and the payload
     * that codec writes carries the wire name as its `type` and can be stored as
     * JSON. Some event stores write an empty payload when JSON encoding fails, and
     * one such row makes the whole ledger unreadable.
     *
     * So does a payload its own codec cannot read. The payload is therefore read
     * back as a store would return it, and the fact that comes out must encode to
     * the same payload: a codec that throws, drops a key or changes a value is
     * refused here, while the fact is still only in memory.
     *
     * The ledger calls this before it records anything, so a refused fact leaves
     * nothing recorded. The same encode runs again when the fact is serialized, but
     * by then the aggregate has already recorded it, and a refusal there would leave
     * a root whose state and version moved for a fact that can never be saved.
     *
     * Record the fact this returns, not the one passed in. It is the one replay will
     * read, and nobody else holds it: a caller's own fact may still change between
     * being checked here and being encoded again for the store.
     *
     * @throws UnsupportedTransactionType when the type is retired, unregistered or registered to another class, the
     *     codec does not support the fact, or the codec writes a `type` other than the wire name, a payload that
     *     JSON cannot hold, or one it does not read back as the same fact (programmer error)
     */
    public function assertRecordable(Transaction $transaction): Transaction
    {
        $type = $transaction->type();
        $wireName = $this->wireNameOf($type);
        $retiredBy = $this->retired[$wireName] ?? null;

        if ($retiredBy !== null) {
            throw UnsupportedTransactionType::retiredType(self::identify($type), $wireName, $retiredBy);
        }

        $payload = $this->encode($transaction);

        try {
            $stored = Json\encode($payload);
        } catch (EncodeException $exception) {
            throw UnsupportedTransactionType::codecRefuses(
                $this->codecs[$wireName]::class,
                $wireName,
                'it wrote a payload that cannot be stored as JSON (' . $exception->getMessage() . ')',
                $exception,
            );
        }

        try {
            $fact = $this->decode(Json\decode($stored));
            $readBack = Json\encode($this->encode($fact));
        } catch (Throwable $exception) {
            throw UnsupportedTransactionType::codecRefuses(
                $this->codecs[$wireName]::class,
                $wireName,
                'it cannot read back the payload it wrote (' . $exception->getMessage() . ')',
                $exception,
            );
        }

        // The payloads stay out of the message: it ends up in logs, and they hold the fact.
        if ($readBack !== $stored) {
            throw UnsupportedTransactionType::codecRefuses(
                $this->codecs[$wireName]::class,
                $wireName,
                'the fact it reads back encodes to a different payload, so replay would change it',
            );
        }

        return $fact;
    }

    /**
     * The fact's complete stored payload, as its codec writes it. A fact of a
     * retired type encodes too, so a stream that holds one can be copied.
     *
     * @return array<string, mixed>
     *
     * @throws UnsupportedTransactionType when the type is unregistered or registered to another class, the codec
     *     does not support the fact, or the codec writes a `type` other than the wire name (programmer error)
     */
    public function encode(Transaction $transaction): array
    {
        $wireName = $this->wireNameOf($transaction->type());
        $codec = $this->codecFor($transaction);
        $payload = $codec->encode($transaction, $wireName);

        if (($payload['type'] ?? null) !== $wireName) {
            throw UnsupportedTransactionType::codecRefuses(
                $codec::class,
                $wireName,
                'it wrote a payload whose "type" is not that wire name, so the fact would not replay as itself',
            );
        }

        return $payload;
    }

    /**
     * Rebuild a fact from its stored payload: resolve its `type` with
     * {@see named()}, then hand the payload to that name's codec.
     *
     * @throws UnsupportedTransactionType when nothing registers the stored name (programmer error)
     */
    public function decode(mixed $payload): Transaction
    {
        $data = Type\dict(Type\array_key(), Type\mixed())->coerce($payload);
        $wireName = Type\non_empty_string()->coerce($data['type'] ?? null);
        $type = $this->named($wireName);

        return $this->codecs[$wireName]->decode($data, $type);
    }

    /**
     * @throws UnsupportedTransactionType
     */
    private function codecFor(Transaction $transaction): TransactionCodec
    {
        $wireName = $this->wireNameOf($transaction->type());
        $codec = $this->codecs[$wireName];

        if (!$codec->supports($transaction)) {
            throw UnsupportedTransactionType::codecRefuses(
                $codec::class,
                $wireName,
                'it does not support ' . $transaction::class,
            );
        }

        return $codec;
    }

    /**
     * @param non-empty-string       $owner
     * @param array<TransactionType> $types
     * @param array<TransactionType> $retiring
     *
     * @throws InvariantViolationException
     */
    private function adding(
        string $owner,
        TransactionCodec $codec,
        array $types,
        array $retiring,
        bool $application,
    ): self {
        $byName = $this->types;
        $codecs = $this->codecs;
        $owners = $this->owners;
        $retired = $this->retired;

        foreach ($retiring as $type) {
            $name = $type->wireName();
            $identity = self::identify($type);

            Psl\invariant(
                Regex\matches($name, self::NAME_PATTERN),
                'Retired wire name "%s" declared by %s must be a lower_snake_case name.',
                $name,
                $owner,
            );

            // A package never owned an application name, so retiring one would only
            // take it away from every application.
            Psl\invariant(
                !Str\starts_with($name, self::APPLICATION_PREFIX),
                'Retired wire name "%s" declared by %s must not start with "%s": that prefix belongs to applications, '
                . 'so no package can retire it.',
                $name,
                $owner,
                self::APPLICATION_PREFIX,
            );

            $holder = $byName[$name] ?? null;

            // Retiring the same type again changes nothing: the first package keeps it.
            if ($holder !== null && self::identify($holder) === $identity && Iter\contains_key($retired, $name)) {
                self::assertSameCodec($codecs[$name], $codec, $identity, $owners[$name], $owner);

                continue;
            }

            if ($holder !== null) {
                Psl\invariant_violation(
                    '%s retires the wire name "%s", but it is registered to %s by %s.',
                    $owner,
                    $name,
                    self::identify($holder),
                    $owners[$name],
                );
            }

            self::assertTypeIsUnnamed($byName, $identity, $name);

            $byName[$name] = $type;
            $codecs[$name] = $codec;
            $owners[$name] = $owner;
            $retired[$name] = $owner;
        }

        $listed = [];

        foreach ($types as $type) {
            $name = $type->wireName();
            $identity = self::identify($type);

            Psl\invariant(
                Regex\matches($name, self::NAME_PATTERN),
                'Transaction type wire name "%s" for %s must be a lower_snake_case name.',
                $name,
                $identity,
            );

            $prefixed = Str\starts_with($name, self::APPLICATION_PREFIX);

            Psl\invariant(
                $prefixed || !$application,
                'Transaction type wire name "%s" for %s must start with "%s": that prefix is what keeps application '
                . 'names apart from package names.',
                $name,
                $identity,
                self::APPLICATION_PREFIX,
            );
            Psl\invariant(
                $application || !$prefixed,
                'Transaction type wire name "%s" for %s must not start with "%s": that prefix is reserved for '
                . 'applications, so %s must choose another.',
                $name,
                $identity,
                self::APPLICATION_PREFIX,
                $owner,
            );

            if (Iter\contains_key($retired, $name)) {
                Psl\invariant_violation(
                    'Transaction type wire name "%s" for %s is retired by %s and can never be registered again.',
                    $name,
                    $identity,
                    $retired[$name],
                );
            }

            $registered = $byName[$name] ?? null;

            if ($registered !== null && self::identify($registered) === $identity) {
                // Listing a type twice in one registration is a mistake in that list,
                // even though registering it again in a later call is harmless.
                Psl\invariant(
                    !Iter\contains($listed, $name),
                    'Transaction type %s is listed more than once in the registration by %s.',
                    $identity,
                    $owner,
                );
                self::assertSameCodec($codecs[$name], $codec, $identity, $owners[$name], $owner);

                $listed[] = $name;

                continue;
            }

            if ($registered !== null) {
                Psl\invariant_violation(
                    'Transaction type wire name "%s" is claimed by both %s (%s) and %s (%s).',
                    $name,
                    self::identify($registered),
                    $owners[$name],
                    $identity,
                    $owner,
                );
            }

            self::assertTypeIsUnnamed($byName, $identity, $name);

            $byName[$name] = $type;
            $codecs[$name] = $codec;
            $owners[$name] = $owner;
            $listed[] = $name;
        }

        return new self($byName, $codecs, $owners, $retired);
    }

    /**
     * Only one codec can store a type, so a second registration naming another
     * would be ignored without a word, and its author would find out from what
     * was stored. The classes are compared, not the objects: a boot that runs
     * twice builds a new codec each time.
     *
     * @param string $identity see {@see identify()}
     *
     * @throws InvariantViolationException when the codecs are of different classes
     */
    private static function assertSameCodec(
        TransactionCodec $registered,
        TransactionCodec $incoming,
        string $identity,
        string $registeredBy,
        string $owner,
    ): void {
        Psl\invariant(
            $registered::class === $incoming::class,
            'Transaction type %s is already stored by %s (registered by %s), so %s cannot register it with %s.',
            $identity,
            $registered::class,
            $registeredBy,
            $owner,
            $incoming::class,
        );
    }

    /**
     * @param array<non-empty-string, TransactionType> $byName
     * @param string                                   $identity see {@see identify()}
     *
     * @throws InvariantViolationException when the type already holds another name
     */
    private static function assertTypeIsUnnamed(array $byName, string $identity, string $name): void
    {
        foreach ($byName as $registeredName => $registeredType) {
            Psl\invariant(
                self::identify($registeredType) !== $identity,
                'Transaction type %s is registered more than once, under "%s" and "%s".',
                $identity,
                $registeredName,
                $name,
            );
        }
    }

    /**
     * What makes two objects the same type: their class, since a type is stateless.
     * The cases of an enum share one class and are different types, so the case
     * counts as well.
     */
    private static function identify(TransactionType $type): string
    {
        return $type instanceof UnitEnum ? $type::class . "::{$type->name}" : $type::class;
    }
}
