<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\Shared\PayloadValues;

/**
 * Stores an {@see AdjustableTransaction}'s amount and nothing else.
 */
final readonly class AdjustableCodec implements TransactionCodec
{
    public function supports(Transaction $transaction): bool
    {
        return $transaction instanceof AdjustableTransaction;
    }

    public function encode(Transaction $transaction, string $wireName): array
    {
        return ['type' => $wireName, 'money' => PayloadValues::money($transaction->money())];
    }

    public function decode(array $payload, TransactionType $type): AdjustableTransaction
    {
        return new AdjustableTransaction(PayloadValues::moneyFrom($payload['money'] ?? null));
    }
}
