<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use BackedEnum;
use InvalidArgumentException;
use Psl\Regex;
use Psl\Str;

/**
 * Where a {@see Transaction} fact came from: what kind of thing produced it
 * ({@see $type}) and which one ({@see $reference}).
 *
 * The ledger defines no provenance kinds of its own. The kinds are yours: pass a
 * lower_snake_case string, or a string-backed enum whose values are your kinds,
 * and the ledger stores its value. Both are stored as the same string, so an
 * enum can be introduced later without touching stored facts.
 *
 * The {@see $reference} is an opaque identifier of whatever produced the fact
 * (for example an invoice id). The ledger stores it for audit and never
 * interprets it beyond equality, so the ledger stays decoupled from every
 * producer's identity types.
 *
 * Stored as `{"type": "...", "reference": "..."}`. Both values are permanent once
 * written.
 */
final readonly class Provenance
{
    /**
     * Anchored with `\z`, not `$`: in PCRE `$` also matches before a final
     * newline, so `"manual\n"` would pass.
     */
    private const string TYPE_PATTERN = '/^[a-z]+(_[a-z]+)*\z/';

    /** @var non-empty-string lower_snake_case */
    public string $type;

    /** @var non-empty-string */
    public string $reference;

    /**
     * @throws InvalidArgumentException when the type is not lower_snake_case (an enum is read by its
     *     value), or the reference is empty or not valid UTF-8 (programmer error)
     */
    public function __construct(string|BackedEnum $type, string $reference)
    {
        $type = self::normalise($type);

        if ($reference === '') {
            throw new InvalidArgumentException('A provenance reference cannot be empty.');
        }

        if (!Str\is_utf8($reference)) {
            throw new InvalidArgumentException(
                'A provenance reference must be valid UTF-8, or it could not be stored.',
            );
        }

        $this->type = $type;
        $this->reference = $reference;
    }

    /**
     * Whether this fact came from that kind of producer. Pass the same string or
     * enum you construct with.
     *
     * @throws InvalidArgumentException when the type is not lower_snake_case (programmer error)
     */
    public function is(string|BackedEnum $type): bool
    {
        return self::normalise($type) === $this->type;
    }

    public function equals(self $other): bool
    {
        return $other->type === $this->type && $other->reference === $this->reference;
    }

    /**
     * @return non-empty-string
     */
    private static function normalise(string|BackedEnum $type): string
    {
        $value = $type instanceof BackedEnum ? (string) $type->value : $type;

        if (!Regex\matches($value, self::TYPE_PATTERN)) {
            throw new InvalidArgumentException("Provenance type \"{$value}\" must be a lower_snake_case name.");
        }

        /** @var non-empty-string $value */
        return $value;
    }
}
