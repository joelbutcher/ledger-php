<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use Psl\Hash;
use Psl\Json;
use Psl\Vec;

/**
 * A short digest of the money an entry moves, so that a ledger can tell a repeat of
 * a posting from a different one under the same source without keeping every entry
 * in memory.
 *
 * It covers the lines, in any order, and the entry a reversal undoes. It leaves out
 * the date: an entry dated "now" gets a new date each time its message is
 * redelivered, and it is still the same posting.
 *
 * It is worked out on every replay and never stored, so how it is made can change.
 *
 * @internal
 */
final class EntryFingerprint
{
    public static function of(JournalEntry $entry): string
    {
        $lines = Vec\sort(Vec\map(
            $entry->lines,
            static fn(JournalLine $line): string => Json\encode(LedgerPayload::journalLine($line)),
        ));
        $reverses = $entry->reverses === null ? null : LedgerPayload::journalSource($entry->reverses);

        return Hash\hash(Json\encode([$lines, $reverses]), Hash\Algorithm::Xxh128);
    }
}
