<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionType;
use RuntimeException;

/**
 * A broken codec: it writes a sound payload, and throws when asked to read one.
 */
final readonly class UnreadableCodec implements TransactionCodec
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
        throw new RuntimeException('decode() is not written yet');
    }
}
