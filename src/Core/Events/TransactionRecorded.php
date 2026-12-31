<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core\Events;

use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;

/**
 * A confirmed {@see Transaction} fact was recorded on the ledger. This is the
 * event your projections and process managers react to. Serialized name:
 * `{prefix}.ledger.transaction_recorded`.
 *
 * The payload's `type` key carries the type's wire name and selects the codec
 * registered for it in {@see TransactionTypeRegistry::global()}, or in the registry
 * your payload serializer was given. Every other key belongs to that codec. A reader that needs more than the ledger's
 * {@see Transaction} interface narrows {@see $transaction} with `instanceof`.
 */
final class TransactionRecorded implements SerializablePayload
{
    public function __construct(
        public readonly Transaction $transaction,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws UnsupportedTransactionType when the fact's type or codec is not registered (programmer error)
     */
    public function toPayload(): array
    {
        return TransactionTypeRegistry::global()->encode($this->transaction);
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @throws UnsupportedTransactionType when nothing registers the stored wire name (programmer error)
     */
    public static function fromPayload(array $payload): static
    {
        return new static(TransactionTypeRegistry::global()->decode($payload));
    }
}
