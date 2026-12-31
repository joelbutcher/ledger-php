<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalSource;
use Psl\Type;
use Psl\Vec;

/**
 * Which postings correct which entries, and which of those corrections still stand. A
 * correction that has itself been reversed in full no longer does, so the entry it
 * corrected can be reversed again.
 *
 * The aggregate adds every correction to this as it is applied, so it is rebuilt by
 * replay and never stored in an event. A snapshot does store it.
 *
 * @internal
 */
final class Corrections
{
    /**
     * @var array<string, list<array{source: JournalSource, inFull: bool}>> source key of an entry => the postings
     *                                                                      that name it as the one they reverse
     */
    private array $corrections = [];

    /**
     * @param ?string $originalFingerprint the {@see EntryFingerprint} of what the original's source posted, or null
     *                                     when that is not in this ledger, so it can't be known to undo it in full
     */
    public function add(JournalSource $original, ?string $originalFingerprint, JournalEntry $correction): void
    {
        $this->corrections[SourceKey::of($original)][] = [
            'source' => $correction->source,
            'inFull' => $originalFingerprint !== null && EntryFingerprint::undoes($correction, $originalFingerprint),
        ];
    }

    public function isEmpty(): bool
    {
        return $this->corrections === [];
    }

    /**
     * For a snapshot; see {@see LedgerSnapshotState}.
     *
     * @return array<string, list<array{source: array{type: string, reference: string}, in_full: bool}>>
     */
    public function toArray(): array
    {
        $payload = [];

        foreach ($this->corrections as $original => $corrections) {
            foreach ($corrections as $correction) {
                $payload[$original][] = [
                    'source' => LedgerPayload::journalSource($correction['source']),
                    'in_full' => $correction['inFull'],
                ];
            }
        }

        return $payload;
    }

    /**
     * Throws whatever its parts throw when the array is not one that {@see toArray()} made.
     */
    public static function fromArray(mixed $payload): self
    {
        $corrections = new self();

        foreach (Type\dict(Type\string(), Type\vec(Type\mixed_dict()))->coerce($payload) as $original => $stored) {
            $corrections->corrections[$original] = Vec\map($stored, static fn(array $correction): array => [
                'source' => LedgerPayload::journalSourceFrom($correction['source'] ?? null),
                'inFull' => Type\bool()->assert($correction['in_full'] ?? null),
            ]);
        }

        return $corrections;
    }

    /**
     * The full reversal of this source's entry that still stands, or null.
     *
     * This calls itself for a reversal of a reversal. It ends, because only an entry
     * already posted can be reversed in full.
     */
    public function fullReversalOf(JournalSource $source): ?JournalSource
    {
        foreach ($this->corrections[SourceKey::of($source)] ?? [] as $correction) {
            if ($correction['inFull'] && $this->fullReversalOf($correction['source']) === null) {
                return $correction['source'];
            }
        }

        return null;
    }

    /**
     * Any correction of this source's entry that still stands, full or partial, or null.
     */
    public function correctionOf(JournalSource $source): ?JournalSource
    {
        foreach ($this->corrections[SourceKey::of($source)] ?? [] as $correction) {
            if ($this->fullReversalOf($correction['source']) === null) {
                return $correction['source'];
            }
        }

        return null;
    }
}
