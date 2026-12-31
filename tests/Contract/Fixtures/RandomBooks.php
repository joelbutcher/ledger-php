<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use Psl\Collection\Vector;
use Psl\Iter;
use Psl\Vec;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Makes random postings the ledger should accept. The same seed always gives the
 * same postings, on every PHP version.
 */
final readonly class RandomBooks
{
    /** Two, no and three decimals, so an amount is never assumed to be in hundredths. */
    private const array CURRENCIES = ['GBP', 'EUR', 'USD', 'JPY', 'KWD'];

    private const array CHART = [
        ['cash',                AccountType::Asset],
        ['receivable:acme',     AccountType::Asset],
        ['receivable:tenant_7', AccountType::Asset],
        ['fees_owed',           AccountType::Liability],
        ['sales',               AccountType::Income],
        ['discounts',           AccountType::ContraIncome],
        ['rent',                AccountType::Expense],
        ['capital',             AccountType::Equity],
    ];

    private Randomizer $random;

    public function __construct(int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    public function between(int $min, int $max): int
    {
        return $this->random->getInt($min, $max);
    }

    /**
     * @template T
     *
     * @param list<T> $items
     *
     * @return T
     */
    public function pick(array $items): mixed
    {
        if ($items === []) {
            throw new RuntimeException('There is nothing to pick from.');
        }

        return $items[$this->between(0, Iter\count($items) - 1)];
    }

    /**
     * @template T
     *
     * @param list<T> $items
     *
     * @return list<T>
     */
    public function shuffle(array $items): array
    {
        return Vec\values($this->random->shuffleArray($items));
    }

    /**
     * @param non-empty-string $id
     */
    public function transaction(string $id, Instant $at): PostedTransaction
    {
        return new PostedTransaction(
            TransactionId::fromString($id),
            $this->pick([new Transfer(), new TransferReversal()]),
            Money::ofMinor($this->between(3, 1_000_000), $this->pick(self::CURRENCIES)),
            new Provenance('invoice', 'inv_' . $id),
            $at,
        );
    }

    /**
     * An entry that posts the transaction, with each side split over up to three accounts.
     */
    public function entryFor(PostedTransaction $transaction): JournalEntry
    {
        return JournalEntry::of(
            JournalSource::fromTransaction($transaction->id()),
            $transaction->occurredAt(),
            new Vector($this->balancedLines($transaction->money())),
        );
    }

    /**
     * An event-backed entry that moves one to three currencies, each balanced on its own.
     *
     * @param non-empty-string $reference
     */
    public function entry(string $reference, Instant $at): JournalEntry
    {
        $lines = [];

        for ($moves = $this->between(1, 3); $moves > 0; $moves--) {
            $amount = Money::ofMinor($this->between(3, 1_000_000), $this->pick(self::CURRENCIES));
            $lines = [...$lines, ...$this->balancedLines($amount)];
        }

        return JournalEntry::of(JournalSource::fromEvent($reference), $at, new Vector($this->shuffle($lines)));
    }

    /**
     * The same source and date, with more money moved.
     */
    public function withMoreMoney(JournalEntry $entry): JournalEntry
    {
        return JournalEntry::of($entry->source, $entry->occurredAt, new Vector([
            ...$entry->lines->toArray(),
            ...$this->balancedLines(Money::ofMinor(500, 'GBP')),
        ]));
    }

    /**
     * The entry's first account under its code but as another type, against an account never opened before.
     *
     * @param non-empty-string $reference
     */
    public function reclassifying(JournalEntry $entry, string $reference, Instant $at): JournalEntry
    {
        $open = $entry->lines->at(0)->account;
        $others = Vec\filter(AccountType::cases(), static fn(AccountType $type): bool => $type !== $open->type);
        $amount = Money::ofMinor($this->between(1, 1_000), 'GBP');

        return JournalEntry::of(JournalSource::fromEvent($reference), $at, new Vector([
            JournalLine::debit(new AccountReference(AccountType::Asset, "new:{$reference}"), $amount),
            JournalLine::credit(new AccountReference($this->pick($others), $open->code), $amount),
        ]));
    }

    /**
     * @return list<JournalLine>
     */
    private function balancedLines(Money $amount): array
    {
        return [
            ...Vec\map($this->split($amount), fn(Money $part): JournalLine => JournalLine::debit(
                $this->account(),
                $part,
            )),
            ...Vec\map($this->split($amount), fn(Money $part): JournalLine => JournalLine::credit(
                $this->account(),
                $part,
            )),
        ];
    }

    /**
     * @return non-empty-list<Money> one to three positive parts that add up to the amount, which is at least 3 minor
     *     units
     */
    private function split(Money $amount): array
    {
        $left = $amount->getMinorAmount()->toInt();
        $currency = $amount->getCurrency()->getCurrencyCode();
        $parts = [];

        for ($more = $this->between(0, 2); $more > 0; $more--) {
            $part = $this->between(1, $left - $more);
            $parts[] = Money::ofMinor($part, $currency);
            $left -= $part;
        }

        return [...$parts, Money::ofMinor($left, $currency)];
    }

    private function account(): AccountReference
    {
        [$code, $type] = $this->pick(self::CHART);

        return new AccountReference($type, $code);
    }
}
