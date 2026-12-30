<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use LogicException;

/**
 * Thrown when a posting names a {@see JournalSource} the ledger has already
 * posted, for the same money. Nothing is recorded.
 *
 * It has a class of its own because it is the one refusal a redelivered message
 * earns by being redelivered: a consumer can catch it and acknowledge the
 * message, without matching on text and without swallowing the other
 * `LogicException`s, which mean broken wiring.
 *
 * It means the posting is in the stored books. The ledger object was loaded with it,
 * and it moved the same money, whatever its date. The two cases that only look like
 * a repeat have classes of their own: {@see SourcePostedDifferently}, and
 * {@see LedgerNotReloaded} for a posting that may never have been saved.
 */
final class SourceAlreadyPosted extends LogicException
{
    public function __construct(
        public readonly JournalSource $source,
    ) {
        parent::__construct(
            "A journal entry for source {$source->type->value}:{$source->reference} has already been recorded.",
        );
    }
}
