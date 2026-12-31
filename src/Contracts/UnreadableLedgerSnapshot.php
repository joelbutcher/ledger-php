<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use LogicException;
use Throwable;

/**
 * Thrown when a ledger is rebuilt from a snapshot that this version of the package
 * can't read, because another version stored it or its state is damaged.
 *
 * Nothing is lost: the events still hold everything. `Infra\EventSourcedLedgerRepository`
 * catches this and replays them, so you see it only if you rebuild a ledger from a
 * snapshot yourself. Do the same: replay, and store a new snapshot.
 */
final class UnreadableLedgerSnapshot extends LogicException
{
    public static function because(Throwable $reason): self
    {
        return new self("This ledger snapshot cannot be read: {$reason->getMessage()}", previous: $reason);
    }
}
