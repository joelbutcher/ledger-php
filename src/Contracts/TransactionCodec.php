<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

/**
 * Writes and reads the stored payload of a recorded {@see Transaction}.
 *
 * The ledger stores a transaction fact as one payload whose `type` key carries
 * the type's wire name. Every other key belongs to the codec registered for that
 * name, so a package that stores richer facts than {@see PostedTransaction} keeps
 * full control of its stored shape, key order included.
 *
 * Register a codec with the types it stores, through
 * {@see TransactionTypePackage::codec()} or
 * {@see \JoelButcher\Ledger\Core\TransactionTypeRegistry::registerApplication()}.
 *
 * A stored payload is permanent: once a codec has written a shape, every later
 * version must read it back.
 */
interface TransactionCodec
{
    /**
     * Whether this codec can store this fact. The ledger asks before anything is
     * recorded, so a fact no codec can write is refused rather than recorded and
     * then left unserializable.
     */
    public function supports(Transaction $transaction): bool;

    /**
     * The complete stored payload, keys in stored order. Its `type` key must
     * equal `$wireName`, which the registry has already resolved and checked.
     *
     * @param non-empty-string $wireName
     *
     * @return array<string, mixed>
     */
    public function encode(Transaction $transaction, string $wireName): array;

    /**
     * Rebuild the fact from a stored payload. `$type` is the type the payload's
     * `type` key resolved to.
     *
     * @param array<array-key, mixed> $payload
     */
    public function decode(array $payload, TransactionType $type): Transaction;
}
