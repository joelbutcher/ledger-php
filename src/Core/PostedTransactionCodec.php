<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\Shared\PayloadValues;
use Psl;
use Psl\Exception\InvariantViolationException;
use Psl\Type;

/**
 * Stores a {@see PostedTransaction} as
 * `{"id", "type", "money", "provenance", "occurred_at"}`, in that order.
 *
 * Register it with the types you record as {@see PostedTransaction}s. The shape
 * is permanent: it is what every fact of those types is stored as.
 */
final readonly class PostedTransactionCodec implements TransactionCodec
{
    public function supports(Transaction $transaction): bool
    {
        return $transaction instanceof PostedTransaction;
    }

    /**
     * @return array{
     *     id: non-empty-string,
     *     type: non-empty-string,
     *     money: array{amount: non-empty-string, currency: non-empty-string},
     *     provenance: array{type: non-empty-string, reference: non-empty-string},
     *     occurred_at: array{second: int, nano: int},
     * }
     *
     * @throws InvariantViolationException when handed a fact it does not {@see supports()} (programmer error)
     */
    public function encode(Transaction $transaction, string $wireName): array
    {
        Psl\invariant(
            $transaction instanceof PostedTransaction,
            'PostedTransactionCodec stores only PostedTransaction facts.',
        );

        return [
            'id' => $transaction->id->value,
            'type' => $wireName,
            'money' => PayloadValues::money($transaction->money),
            'provenance' => LedgerPayload::provenance($transaction->provenance),
            'occurred_at' => PayloadValues::instant($transaction->occurredAt),
        ];
    }

    public function decode(array $payload, TransactionType $type): PostedTransaction
    {
        return new PostedTransaction(
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['id'] ?? null)),
            $type,
            PayloadValues::moneyFrom($payload['money'] ?? null),
            LedgerPayload::provenanceFrom($payload['provenance'] ?? null),
            PayloadValues::instantFrom($payload['occurred_at'] ?? null),
        );
    }
}
