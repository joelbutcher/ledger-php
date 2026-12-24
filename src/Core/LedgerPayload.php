<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSide;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\JournalSourceType;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\Shared\PayloadValues;
use Psl\Collection\Vector;
use Psl\Type;
use Psl\Vec;

/**
 * The wire shapes for ledger value objects inside event payloads, the ledger's
 * counterpart to {@see PayloadValues} (which it uses for `Money` and `Instant`).
 *
 * Every ledger event encodes its value objects through these helpers, and so
 * should a {@see \JoelButcher\Ledger\Contracts\TransactionCodec} or an event of
 * your own that embeds one. The shapes are written into stored events, so they
 * are permanent, and one encoding per type is what keeps history readable.
 */
final class LedgerPayload
{
    /**
     * @return array{label: non-empty-string, closes_at: array{second: int, nano: int}}
     */
    public static function accountingPeriod(AccountingPeriod $period): array
    {
        return ['label' => $period->label, 'closes_at' => PayloadValues::instant($period->closesAt)];
    }

    public static function accountingPeriodFrom(mixed $payload): AccountingPeriod
    {
        $data = self::fields($payload);

        return new AccountingPeriod(
            Type\non_empty_string()->coerce($data['label'] ?? null),
            PayloadValues::instantFrom($data['closes_at'] ?? null),
        );
    }

    /**
     * @return array{type: non-empty-string, reference: non-empty-string}
     */
    public static function provenance(Provenance $provenance): array
    {
        return ['type' => $provenance->type, 'reference' => $provenance->reference];
    }

    public static function provenanceFrom(mixed $payload): Provenance
    {
        $data = self::fields($payload);

        return new Provenance(
            Type\non_empty_string()->coerce($data['type'] ?? null),
            Type\non_empty_string()->coerce($data['reference'] ?? null),
        );
    }

    /**
     * @return array{type: non-empty-string, reference: non-empty-string}
     */
    public static function journalSource(JournalSource $source): array
    {
        return ['type' => $source->type->value, 'reference' => $source->reference];
    }

    public static function journalSourceFrom(mixed $payload): JournalSource
    {
        $data = self::fields($payload);
        $reference = Type\non_empty_string()->coerce($data['reference'] ?? null);

        return match (JournalSourceType::from(Type\non_empty_string()->coerce($data['type'] ?? null))) {
            JournalSourceType::Transaction => JournalSource::fromTransaction(TransactionId::fromString($reference)),
            JournalSourceType::Event => JournalSource::fromEvent($reference),
        };
    }

    /**
     * @return array{type: non-empty-string, code: non-empty-string}
     */
    public static function accountReference(AccountReference $account): array
    {
        return ['type' => $account->type->value, 'code' => $account->code];
    }

    public static function accountReferenceFrom(mixed $payload): AccountReference
    {
        $data = self::fields($payload);

        return new AccountReference(
            AccountType::from(Type\non_empty_string()->coerce($data['type'] ?? null)),
            Type\non_empty_string()->coerce($data['code'] ?? null),
        );
    }

    /**
     * @return array{
     *     account: array{type: non-empty-string, code: non-empty-string},
     *     amount: array{amount: non-empty-string, currency: non-empty-string},
     *     side: non-empty-string,
     * }
     */
    public static function journalLine(JournalLine $line): array
    {
        return [
            'account' => self::accountReference($line->account),
            'amount' => PayloadValues::money($line->amount),
            'side' => $line->side->value,
        ];
    }

    public static function journalLineFrom(mixed $payload): JournalLine
    {
        $data = self::fields($payload);

        $account = self::accountReferenceFrom($data['account'] ?? null);
        $amount = PayloadValues::moneyFrom($data['amount'] ?? null);

        return match (JournalSide::from(Type\non_empty_string()->coerce($data['side'] ?? null))) {
            JournalSide::Debit => JournalLine::debit($account, $amount),
            JournalSide::Credit => JournalLine::credit($account, $amount),
        };
    }

    /**
     * `reverses` is written only for a reversal, so every other entry keeps the
     * shape it has always had.
     *
     * @return array{
     *     source: array{type: non-empty-string, reference: non-empty-string},
     *     occurred_at: array{second: int, nano: int},
     *     lines: list<array{
     *         account: array{type: non-empty-string, code: non-empty-string},
     *         amount: array{amount: non-empty-string, currency: non-empty-string},
     *         side: non-empty-string,
     *     }>,
     *     reverses?: array{type: non-empty-string, reference: non-empty-string},
     * }
     */
    public static function journalEntry(JournalEntry $entry): array
    {
        $payload = [
            'source' => self::journalSource($entry->source),
            'occurred_at' => PayloadValues::instant($entry->occurredAt),
            'lines' => Vec\map($entry->lines, static fn(JournalLine $line): array => self::journalLine($line)),
        ];

        if ($entry->reverses !== null) {
            $payload['reverses'] = self::journalSource($entry->reverses);
        }

        return $payload;
    }

    public static function journalEntryFrom(mixed $payload): JournalEntry
    {
        $data = self::fields($payload);
        $lines = Type\vec(Type\mixed())->coerce($data['lines'] ?? null);
        $reverses = $data['reverses'] ?? null;

        return JournalEntry::of(
            self::journalSourceFrom($data['source'] ?? null),
            PayloadValues::instantFrom($data['occurred_at'] ?? null),
            new Vector(Vec\map($lines, static fn(mixed $line): JournalLine => self::journalLineFrom($line))),
            $reverses === null ? null : self::journalSourceFrom($reverses),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(mixed $payload): array
    {
        return Type\dict(Type\string(), Type\mixed())->coerce($payload);
    }
}
