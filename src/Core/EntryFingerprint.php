<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use Psl\Hash;
use Psl\Json;
use Psl\Str\Byte;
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
 * It is worked out on every replay and never stored in an event, so how it is made can
 * change. A snapshot does store it, so change {@see LedgerSnapshotState::VERSION} too.
 *
 * @internal
 */
final class EntryFingerprint
{
    public static function of(JournalEntry $entry): string
    {
        $lines = self::ofLines($entry);

        return $entry->reverses === null
            ? $lines
            : $lines . self::hash(Json\encode(LedgerPayload::journalSource($entry->reverses)));
    }

    /**
     * Whether an entry moves exactly the money that the fingerprinted one did, the other
     * way round. Only the lines count: the original may be a reversal itself.
     */
    public static function undoes(JournalEntry $reversal, string $original): bool
    {
        // The source is only a name for the mirror image, and must differ from the reversal's own.
        $mirror = $reversal->reversedAs(
            JournalSource::fromEvent("{$reversal->source->reference}:mirror"),
            $reversal->occurredAt,
        );

        return Byte\starts_with($original, self::ofLines($mirror));
    }

    private static function ofLines(JournalEntry $entry): string
    {
        return self::hash(Json\encode(Vec\sort(Vec\map(
            $entry->lines,
            static fn(JournalLine $line): string => Json\encode(LedgerPayload::journalLine($line)),
        ))));
    }

    private static function hash(string $text): string
    {
        return Hash\hash($text, Hash\Algorithm::Xxh128);
    }
}
