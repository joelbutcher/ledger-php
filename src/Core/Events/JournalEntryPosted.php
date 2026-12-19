<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core\Events;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Core\LedgerPayload;

/**
 * A balanced {@see JournalEntry} was posted to the ledger, either for a recorded
 * transaction or for a domain event of your own. Serialized name:
 * `{prefix}.ledger.journal_entry_posted`.
 */
final class JournalEntryPosted implements SerializablePayload
{
    public function __construct(
        public readonly JournalEntry $entry,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return LedgerPayload::journalEntry($this->entry);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(LedgerPayload::journalEntryFrom($payload));
    }
}
