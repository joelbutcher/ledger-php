<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use LogicException;

/**
 * Thrown when a posting names a {@see JournalSource} the ledger has already
 * posted, but moves different money: other accounts, sides or amounts, or a
 * reversal of another entry. Nothing is recorded.
 *
 * It is not a {@see SourceAlreadyPosted}, because it is not a repeat. Two facts
 * share one source, and the second is **not** in the books, so a consumer must
 * not acknowledge it. Look for a source reference that is not unique, or a
 * posting rule that changed between two deliveries of one message.
 */
final class SourcePostedDifferently extends LogicException
{
    public function __construct(
        public readonly JournalSource $source,
    ) {
        parent::__construct(
            "Source {$source->type->value}:{$source->reference} already posted different money, "
            . 'and a source can be posted only once.',
        );
    }
}
