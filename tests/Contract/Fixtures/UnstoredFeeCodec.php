<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionType;
use Psl\Dict;

/**
 * Never writes a {@see MemoTransaction}'s fee, so the payload reads back as the same
 * payload but the fact it gives posts less than the one it was written from.
 */
final readonly class UnstoredFeeCodec implements TransactionCodec
{
    public function supports(Transaction $transaction): bool
    {
        return $transaction instanceof MemoTransaction;
    }

    public function encode(Transaction $transaction, string $wireName): array
    {
        return Dict\filter_keys(
            new MemoCodec()->encode($transaction, $wireName),
            static fn(string $key): bool => $key !== 'fee',
        );
    }

    public function decode(array $payload, TransactionType $type): MemoTransaction
    {
        return new MemoCodec()->decode($payload, $type);
    }
}
