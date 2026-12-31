<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use LogicException;

/**
 * Thrown when {@see LedgerAggregateRoot::reverse()} is asked to undo an entry that a
 * stored posting already undoes in full, named by `$reversedBy`. Nothing is recorded.
 * A refund and a cancellation of one sale end here.
 *
 * It is not a {@see SourceAlreadyPosted}, because the source asked for has posted
 * nothing. The money is already put right, though, so a consumer that only wants the
 * entry undone can acknowledge its message.
 */
final class EntryAlreadyReversed extends LogicException
{
    public function __construct(
        public readonly JournalSource $source,
        public readonly JournalSource $reversedBy,
    ) {
        parent::__construct(
            "The entry for source {$source->type->value}:{$source->reference} is already reversed by "
            . "{$reversedBy->type->value}:{$reversedBy->reference}.",
        );
    }
}
