<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

/**
 * The side of a double-entry {@see JournalLine}. Backing values are permanent
 * wire identifiers stored in serialized journal-entry payloads, so they must
 * never be renamed.
 */
enum JournalSide: string
{
    case Debit = 'debit';
    case Credit = 'credit';
}
