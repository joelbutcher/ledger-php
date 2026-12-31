<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use LogicException;

/**
 * Thrown when {@see LedgerAggregateRoot::reverse()} is asked to undo an entry that a
 * stored posting already corrects, but does not undo. `$correctedBy` names one such
 * posting. Nothing is recorded.
 *
 * The entry is **not** reversed, so a consumer must not acknowledge the message, and
 * trying again gives the same answer. Undoing all of the entry would correct too
 * much. Post what is left with {@see LedgerAggregateRoot::recordEntry()}, or reverse
 * the correction first.
 */
final class EntryPartlyCorrected extends LogicException
{
    public function __construct(
        public readonly JournalSource $source,
        public readonly JournalSource $correctedBy,
    ) {
        parent::__construct(
            "The entry for source {$source->type->value}:{$source->reference} is corrected by "
            . "{$correctedBy->type->value}:{$correctedBy->reference}, so it cannot be reversed in full as well.",
        );
    }
}
