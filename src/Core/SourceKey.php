<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use JoelButcher\Ledger\Contracts\JournalSource;

/**
 * A source as one string, to index what the ledger holds in memory. The type is part
 * of it, so a transaction and an event with the same reference stay apart.
 *
 * @internal
 */
final class SourceKey
{
    public static function of(JournalSource $source): string
    {
        return "{$source->type->value}:{$source->reference}";
    }
}
