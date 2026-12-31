<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use LogicException;

/**
 * Thrown when a posting names a {@see JournalSource} that this same ledger object
 * recorded itself, rather than loaded from the store. Nothing is recorded.
 *
 * The object cannot know whether that first posting was saved. If saving failed, it
 * is lost: the object no longer holds the events, and saving it again stores
 * nothing. So this is not a {@see SourceAlreadyPosted}, and a consumer must not
 * acknowledge it. Load the ledger again and repeat the posting: the reloaded ledger
 * records it, or answers `SourceAlreadyPosted` because it is stored after all.
 *
 * {@see LedgerAggregateRoot::reverse()} throws it too, when this object recorded the
 * entry to undo or the reversal that already undoes it.
 */
final class LedgerNotReloaded extends LogicException
{
    public function __construct(
        public readonly JournalSource $source,
    ) {
        parent::__construct(
            "Source {$source->type->value}:{$source->reference} was recorded on this ledger object, which cannot "
            . 'tell whether it was saved. Load the ledger again first.',
        );
    }
}
