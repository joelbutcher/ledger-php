<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Infra;

use EventSauce\EventSourcing\Serialization\ConstructingPayloadSerializer;
use EventSauce\EventSourcing\Serialization\PayloadSerializer;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;

/**
 * Stores and reads transactions through the registry you give it, instead of
 * {@see TransactionTypeRegistry::global()}. You need it only when one process holds
 * ledgers that store a type differently, or keep separate sets of types.
 *
 * Give the ledger's repository the same registry. The ledger checks each transaction
 * against the registry it was given, and this class writes it, so two different ones
 * can store a transaction that was checked in another shape:
 *
 * ```php
 * $serializer = new ConstructingMessageSerializer($inflector, new LedgerPayloadSerializer($types));
 * $ledgers = new EventSourcedLedgerRepository($messageRepository, $inflector, types: $types);
 * ```
 *
 * The stored format is the same. Every other event, of the ledger's or your own, goes
 * to the serializer passed second.
 */
final readonly class LedgerPayloadSerializer implements PayloadSerializer
{
    public function __construct(
        private TransactionTypeRegistry $types,
        private PayloadSerializer $others = new ConstructingPayloadSerializer(),
    ) {}

    /**
     * @return array<array-key, mixed>
     */
    public function serializePayload(object $event): array
    {
        return $event instanceof TransactionRecorded
            ? $this->types->encode($event->transaction)
            : $this->others->serializePayload($event);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $className
     * @param array<array-key, mixed> $payload
     *
     * @return T|TransactionRecorded
     */
    public function unserializePayload(string $className, array $payload): object
    {
        return $className === TransactionRecorded::class
            ? new TransactionRecorded($this->types->decode($payload))
            : $this->others->unserializePayload($className, $payload);
    }
}
