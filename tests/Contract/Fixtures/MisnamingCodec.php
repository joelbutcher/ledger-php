<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\PostedTransactionCodec;

/**
 * A broken codec: it supports every fact, and writes them under a `type` that is
 * not the wire name it was handed.
 */
final readonly class MisnamingCodec implements TransactionCodec
{
    public function supports(Transaction $transaction): bool
    {
        return true;
    }

    public function encode(Transaction $transaction, string $wireName): array
    {
        return ['id' => $transaction->id()->value, 'type' => 'something_else'];
    }

    public function decode(array $payload, TransactionType $type): Transaction
    {
        return new PostedTransactionCodec()->decode($payload, $type);
    }
}
