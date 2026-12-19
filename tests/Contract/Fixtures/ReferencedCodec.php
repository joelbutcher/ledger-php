<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\Shared\PayloadValues;
use LogicException;
use Psl\Type;
use Psl\Vec;

/**
 * Mirrors, key for key, the payload the upstream package stored for a recorded
 * transaction before the extraction:
 * `{id, type, money, external_ref {provider, type, id}, provenance, occurred_at, taxes?}`,
 * with `taxes` written only when there are any, as `[{code, amount}]`.
 *
 * It proves the codec seam carries a consumer's shape through unchanged: a key
 * in the middle of the payload, and a key that is sometimes absent.
 */
final readonly class ReferencedCodec implements TransactionCodec
{
    public function supports(Transaction $transaction): bool
    {
        return $transaction instanceof ReferencedTransaction;
    }

    public function encode(Transaction $transaction, string $wireName): array
    {
        if (!$transaction instanceof ReferencedTransaction) {
            throw new LogicException('ReferencedCodec stores only ReferencedTransaction facts.');
        }

        $payload = [
            'id' => $transaction->id->toString(),
            'type' => $wireName,
            'money' => PayloadValues::money($transaction->money),
            'external_ref' => [
                'provider' => $transaction->referenceSource,
                'type' => $transaction->referenceType,
                'id' => $transaction->referenceId,
            ],
            'provenance' => [
                'type' => $transaction->provenance->type,
                'reference' => $transaction->provenance->reference,
            ],
            'occurred_at' => PayloadValues::instant($transaction->occurredAt),
        ];

        if ($transaction->taxes !== []) {
            $payload['taxes'] = Vec\map($transaction->taxes, static fn(TaxLine $tax): array => [
                'code' => $tax->code,
                'amount' => PayloadValues::money($tax->amount),
            ]);
        }

        return $payload;
    }

    public function decode(array $payload, TransactionType $type): Transaction
    {
        $reference = Type\dict(Type\string(), Type\mixed())->coerce($payload['external_ref'] ?? null);
        $provenance = Type\dict(Type\string(), Type\mixed())->coerce($payload['provenance'] ?? null);
        $taxes = Type\vec(Type\dict(Type\string(), Type\mixed()))->coerce($payload['taxes'] ?? []);

        return new ReferencedTransaction(
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['id'] ?? null)),
            $type,
            PayloadValues::moneyFrom($payload['money'] ?? null),
            Type\non_empty_string()->coerce($reference['provider'] ?? null),
            Type\string()->coerce($reference['type'] ?? null),
            Type\string()->coerce($reference['id'] ?? null),
            new Provenance(
                Type\non_empty_string()->coerce($provenance['type'] ?? null),
                Type\non_empty_string()->coerce($provenance['reference'] ?? null),
            ),
            PayloadValues::instantFrom($payload['occurred_at'] ?? null),
            Vec\map(
                $taxes,
                static fn(array $tax): TaxLine => new TaxLine(
                    Type\non_empty_string()->coerce($tax['code'] ?? null),
                    PayloadValues::moneyFrom($tax['amount'] ?? null),
                ),
            ),
        );
    }
}
