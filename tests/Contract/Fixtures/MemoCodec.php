<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\Shared\PayloadValues;
use LogicException;
use Psl\Type;

/**
 * Stores a {@see MemoTransaction} as `{id, type, money, memo, occurred_at, fee?}`:
 * a key between two the ledger's own codec writes, and one written only when
 * present, to prove the codec owns the whole shape and its order.
 */
final readonly class MemoCodec implements TransactionCodec
{
    public function supports(Transaction $transaction): bool
    {
        return $transaction instanceof MemoTransaction;
    }

    public function encode(Transaction $transaction, string $wireName): array
    {
        if (!$transaction instanceof MemoTransaction) {
            throw new LogicException('MemoCodec stores only MemoTransaction facts.');
        }

        $payload = [
            'id' => $transaction->id->value,
            'type' => $wireName,
            'money' => PayloadValues::money($transaction->money),
            'memo' => $transaction->memo,
            'occurred_at' => PayloadValues::instant($transaction->occurredAt),
        ];

        if ($transaction->fee !== null) {
            $payload['fee'] = PayloadValues::money($transaction->fee);
        }

        return $payload;
    }

    public function decode(array $payload, TransactionType $type): MemoTransaction
    {
        $fee = $payload['fee'] ?? null;

        return new MemoTransaction(
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['id'] ?? null)),
            $type,
            PayloadValues::moneyFrom($payload['money'] ?? null),
            Type\string()->coerce($payload['memo'] ?? null),
            PayloadValues::instantFrom($payload['occurred_at'] ?? null),
            $fee === null ? null : PayloadValues::moneyFrom($fee),
        );
    }
}
