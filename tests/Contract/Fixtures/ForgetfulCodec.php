<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A broken codec: it stores a memo and reads the fact back without it.
 */
final readonly class ForgetfulCodec implements TransactionCodec
{
    public function supports(Transaction $transaction): bool
    {
        return new MemoCodec()->supports($transaction);
    }

    public function encode(Transaction $transaction, string $wireName): array
    {
        return new MemoCodec()->encode($transaction, $wireName);
    }

    public function decode(array $payload, TransactionType $type): Transaction
    {
        return new MemoCodec()->decode(['memo' => ''] + $payload, $type);
    }
}
