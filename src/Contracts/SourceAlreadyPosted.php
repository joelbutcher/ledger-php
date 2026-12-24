<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use LogicException;

/**
 * Thrown when a posting names a {@see JournalSource} the ledger has already
 * posted. Nothing is recorded.
 *
 * It has a class of its own because it is the one refusal a redelivered message
 * earns by being redelivered: a consumer can catch it and acknowledge the
 * message, without matching on text and without swallowing the other
 * `LogicException`s, which mean broken wiring.
 *
 * It says only that the source is taken. The ledger remembers sources, not what
 * each one posted, so it cannot tell a repeat of the same entry from a different
 * entry that reuses the source. If that can happen in your system, compare the
 * two before treating this as success.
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
