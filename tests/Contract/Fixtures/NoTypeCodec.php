<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\PostedTransactionCodec;

/**
 * A broken codec that leaves the `type` key out of what it writes.
 */
final readonly class NoTypeCodec implements TransactionCodec
{
    public function supports(Transaction $transaction): bool
    {
        return true;
    }

    public function encode(Transaction $transaction, string $wireName): array
    {
        return ['id' => $transaction->id()->value];
    }

    public function decode(array $payload, TransactionType $type): Transaction
    {
        return new PostedTransactionCodec()->decode($payload, $type);
    }
}
