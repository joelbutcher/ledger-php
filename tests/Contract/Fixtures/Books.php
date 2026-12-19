<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use Psl\Collection\Vector;

/**
 * A tiny chart and posting rule for the test suite: every transfer moves money
 * from `receivable:acme` into `cash`, in the direction its type declares.
 */
final class Books
{
    public const int AT = 1_750_000_000;

    /**
     * Registers every fixture type with the global registry. Idempotent.
     */
    public static function register(): void
    {
        FixturePackage::register();
        TransactionTypeRegistry::registerApplication(new MemoCodec(), new MemoTransfer());
    }

    public static function cash(): AccountReference
    {
        return new AccountReference(AccountType::Asset, 'cash');
    }

    public static function receivable(): AccountReference
    {
        return new AccountReference(AccountType::Asset, 'receivable:acme');
    }

    public static function sales(): AccountReference
    {
        return new AccountReference(AccountType::Income, 'sales');
    }

    public static function fees(): AccountReference
    {
        return new AccountReference(AccountType::Liability, 'fees_owed');
    }

    public static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    /**
     * @param non-empty-string $id
     */
    public static function transfer(
        string $id,
        string $amount = '42.00',
        int $at = self::AT,
        ?TransactionType $type = null,
    ): PostedTransaction {
        return new PostedTransaction(
            TransactionId::fromString($id),
            $type ?? new Transfer(),
            self::gbp($amount),
            new Provenance('invoice', 'inv_' . $id),
            Instant::of($at),
        );
    }

    /**
     * The entry a transaction posts: its amount, from the receivable into cash,
     * oriented by its type's direction.
     */
    public static function posted(Transaction $transaction): JournalEntry
    {
        $pair = $transaction->type()->direction()->orient(new AccountPair(self::cash(), self::receivable()));

        return JournalEntry::of(
            JournalSource::fromTransaction($transaction->id()),
            $transaction->occurredAt(),
            new Vector([
                JournalLine::debit($pair->debit, $transaction->money()),
                JournalLine::credit($pair->credit, $transaction->money()),
            ]),
        );
    }

    /**
     * An event-backed entry: a sale agreed, income earned and owed by the customer.
     *
     * @param non-empty-string $reference
     */
    public static function sale(string $reference, string $amount = '100.00', int $at = self::AT): JournalEntry
    {
        return JournalEntry::of(JournalSource::fromEvent($reference), Instant::of($at), new Vector([
            JournalLine::debit(self::receivable(), self::gbp($amount)),
            JournalLine::credit(self::sales(), self::gbp($amount)),
        ]));
    }
}
