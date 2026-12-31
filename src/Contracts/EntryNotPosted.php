<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use LogicException;

/**
 * Thrown when {@see LedgerAggregateRoot::reverse()} is asked to undo an entry this
 * ledger has not posted. Nothing is recorded.
 *
 * The posting may only be late, as when a cancellation overtakes the sale it cancels,
 * so a consumer can put the message back and try again, a limited number of times. If
 * the entry is in another ledger, or was refused when it was posted, waiting won't help.
 */
final class EntryNotPosted extends LogicException
{
    public function __construct(
        public readonly JournalSource $source,
    ) {
        parent::__construct(
            "Source {$source->type->value}:{$source->reference} has posted nothing in this ledger, "
            . 'so there is no entry to reverse.',
        );
    }
}
