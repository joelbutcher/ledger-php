<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use Brick\DateTime\Instant;
use InvalidArgumentException;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\UnreadableLedgerSnapshot;
use JoelButcher\Ledger\Core\Shared\PayloadValues;
use Psl\Iter;
use Psl\Type;
use Throwable;

/**
 * What a ledger remembers of its events, as the plain array a snapshot stores. It holds
 * only strings, integers, booleans, null and arrays of them, so it survives JSON.
 *
 * A snapshot is a copy that replay can always make again, not history, so its shape may
 * change. {@see VERSION} says which shape it has. Raise it whenever this array changes,
 * and also whenever the ledger would remember something else for the same events, such as
 * an {@see EntryFingerprint} made in a new way. Older snapshots are then ignored, and
 * their ledgers replayed. Forgetting to raise it would make a ledger trust a state that
 * its own events contradict.
 *
 * @internal
 */
final readonly class LedgerSnapshotState
{
    public const int VERSION = 1;

    /**
     * @param array<string, string> $postedSources source key => {@see EntryFingerprint}
     * @param array<string, AccountType> $openedAccounts account code => classification
     */
    public function __construct(
        public array $postedSources,
        public array $openedAccounts,
        public ?Instant $closedThrough,
        public Corrections $corrections,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $accounts = [];

        foreach ($this->openedAccounts as $code => $type) {
            // PHP turns a code such as 1000 into an integer key. A list of accounts keeps it a string.
            $accounts[] = ['type' => $type->value, 'code' => (string) $code];
        }

        return [
            'version' => self::VERSION,
            'posted_sources' => $this->postedSources,
            'opened_accounts' => $accounts,
            'closed_through' => $this->closedThrough === null ? null : PayloadValues::instant($this->closedThrough),
            'corrections' => $this->corrections->toArray(),
        ];
    }

    /**
     * @throws UnreadableLedgerSnapshot when another version stored it, or it is damaged
     */
    public static function fromArray(mixed $state): self
    {
        try {
            $data = Type\dict(Type\string(), Type\mixed())->assert($state);
            Type\literal_scalar(self::VERSION)->assert(self::part($data, 'version'));
            $closedThrough = self::part($data, 'closed_through');
            $accounts = [];

            foreach (Type\vec(Type\mixed())->coerce(self::part($data, 'opened_accounts')) as $stored) {
                $account = LedgerPayload::accountReferenceFrom($stored);
                $accounts[$account->code] = $account->type;
            }

            return new self(
                Type\dict(Type\string(), Type\string())->coerce(self::part($data, 'posted_sources')),
                $accounts,
                $closedThrough === null ? null : PayloadValues::instantFrom($closedThrough),
                Corrections::fromArray(self::part($data, 'corrections')),
            );
        } catch (Throwable $reason) {
            throw UnreadableLedgerSnapshot::because($reason);
        }
    }

    /**
     * Every part must be there. A missing closing date must not read as books that are open.
     *
     * @param array<string, mixed> $data
     */
    private static function part(array $data, string $name): mixed
    {
        return Iter\contains_key($data, $name)
            ? $data[$name]
            : throw new InvalidArgumentException("It has no \"{$name}\".");
    }
}
