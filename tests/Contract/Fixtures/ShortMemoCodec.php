<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionType;
use Psl\Type;

/** Stores what {@see MemoCodec} does, under another name for the memo. */
final readonly class ShortMemoCodec implements TransactionCodec
{
    private MemoCodec $codec;

    public function __construct()
    {
        $this->codec = new MemoCodec();
    }

    public function supports(Transaction $transaction): bool
    {
        return $this->codec->supports($transaction);
    }

    public function encode(Transaction $transaction, string $wireName): array
    {
        $payload = $this->codec->encode($transaction, $wireName);
        $payload['m'] = $payload['memo'] ?? null;
        unset($payload['memo']);

        return $payload;
    }

    public function decode(array $payload, TransactionType $type): Transaction
    {
        return $this->codec->decode([...$payload, 'memo' => Type\string()->coerce($payload['m'] ?? null)], $type);
    }
}
