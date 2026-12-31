<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\DateTime\Instant;
use Brick\Money\Context\CustomContext;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\UnbalancedJournalEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\MutableVector;
use Psl\Collection\Vector;

#[CoversClass(JournalEntry::class)]
#[CoversClass(UnbalancedJournalEntry::class)]
final class JournalEntryTest extends TestCase
{
    private function ar(): AccountReference
    {
        return new AccountReference(AccountType::Asset, 'receivable');
    }

    private function revenue(): AccountReference
    {
        return new AccountReference(AccountType::Income, 'revenue');
    }

    /**
     * @param list<JournalLine> $lines
     */
    private function entry(array $lines): JournalEntry
    {
        return JournalEntry::of(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            Instant::of(1_750_000_000),
            new Vector($lines),
        );
    }

    #[Test]
    public function itBalancesWhenDebitsEqualCreditsInASingleCurrency(): void
    {
        $entry = $this->entry([
            JournalLine::debit($this->ar(), Money::of('42.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
        ]);

        self::assertTrue($entry->source->equals(JournalSource::fromTransaction(TransactionId::fromString('txn-1'))));
        self::assertTrue($entry->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertCount(2, $entry->lines);
    }

    #[Test]
    public function itBalancesWhenSplitCreditsSumToTheDebitDownToTheMinorUnit(): void
    {
        $entry = $this->entry([
            JournalLine::debit($this->ar(), Money::of('100.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('99.99', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('0.01', 'GBP')),
        ]);

        self::assertCount(3, $entry->lines);
    }

    #[Test]
    public function itBalancesWhenSplitDebitsSumToTheCredit(): void
    {
        // Two debit lines in one currency: the running debit total must accumulate,
        // not be overwritten by the last line.
        $entry = $this->entry([
            JournalLine::debit($this->ar(), Money::of('30.00', 'GBP')),
            JournalLine::debit($this->ar(), Money::of('12.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
        ]);

        self::assertCount(3, $entry->lines);
    }

    #[Test]
    public function itBalancesEachCurrencyIndependentlyInAMultiCurrencyEntry(): void
    {
        $entry = $this->entry([
            JournalLine::debit($this->ar(), Money::of('42.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            JournalLine::debit($this->ar(), Money::of('10.00', 'USD')),
            JournalLine::credit($this->revenue(), Money::of('10.00', 'USD')),
        ]);

        self::assertCount(4, $entry->lines);
    }

    #[Test]
    public function aDebitHeavyImbalanceReportsThePositiveDifferenceForTheCurrency(): void
    {
        $message = $this->imbalanceMessage([
            JournalLine::debit($this->ar(), Money::of('100.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('99.99', 'GBP')),
        ]);

        self::assertSame(
            'Journal entry does not balance to zero for currency GBP: debits minus credits is GBP 0.01.',
            $message,
        );
    }

    #[Test]
    public function aCreditHeavyImbalanceReportsTheNegativeDifferenceForTheCurrency(): void
    {
        $message = $this->imbalanceMessage([
            JournalLine::debit($this->ar(), Money::of('9.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('10.00', 'GBP')),
        ]);

        self::assertSame(
            'Journal entry does not balance to zero for currency GBP: debits minus credits is GBP -1.00.',
            $message,
        );
    }

    #[Test]
    public function itRejectsAnEntryWhereOneCurrencyBalancesButAnotherDoesNot(): void
    {
        $message = $this->imbalanceMessage([
            JournalLine::debit($this->ar(), Money::of('42.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            JournalLine::debit($this->ar(), Money::of('10.00', 'USD')),
            JournalLine::credit($this->revenue(), Money::of('9.00', 'USD')),
        ]);

        self::assertSame(
            'Journal entry does not balance to zero for currency USD: debits minus credits is USD 1.00.',
            $message,
        );
    }

    /** Brick can't add these two together. Whether they may be posted is for the ledger to say. */
    #[Test]
    public function itBalancesAmountsHeldInDifferentContexts(): void
    {
        $entry = $this->entry([
            JournalLine::debit($this->ar(), Money::of('42.000', 'GBP', new CustomContext(3))),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
        ]);

        self::assertCount(2, $entry->lines);
    }

    #[Test]
    public function itReportsADifferenceSmallerThanTheMinorUnitExactly(): void
    {
        self::assertSame('Journal entry does not balance to zero for currency GBP: debits minus credits is GBP 0.001.', $this->imbalanceMessage([
            JournalLine::debit($this->ar(), Money::of('42.001', 'GBP', new CustomContext(3))),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
        ]));
    }

    #[Test]
    public function itRejectsAnEntryWithNoLinesWithAnExplicitMessage(): void
    {
        try {
            $this->entry([]);

            self::fail('An empty entry must throw.');
        } catch (UnbalancedJournalEntry $e) {
            self::assertSame('A journal entry must contain at least one line.', $e->getMessage());
        }
    }

    #[Test]
    public function aLineAppendedToTheCallersVectorAfterwardsNeverReachesTheEntry(): void
    {
        // The caller keeps a handle on a mutable vector. If the entry stored that
        // reference, appending a line after of() had checked the balance would
        // smuggle an unbalanced posting into an entry already proven to balance.
        $debit = JournalLine::debit($this->ar(), Money::of('42.00', 'GBP'));
        $credit = JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP'));
        $source = new MutableVector([$debit, $credit]);

        $entry = JournalEntry::of(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            Instant::of(1_750_000_000),
            $source,
        );

        $source->add(JournalLine::debit($this->ar(), Money::of('1000.00', 'GBP')));
        $source->set(0, JournalLine::debit($this->ar(), Money::of('7.00', 'GBP')));

        self::assertSame([$debit, $credit], $entry->lines->toArray());

        // Still balanced: rebuilding from what the entry holds passes the same check.
        $reversal = $entry->reversedAs(
            JournalSource::fromTransaction(TransactionId::fromString('txn-2')),
            Instant::of(1_750_000_001),
        );
        self::assertCount(2, $reversal->lines);
    }

    /**
     * @param list<JournalLine> $lines
     */
    private function imbalanceMessage(array $lines): string
    {
        try {
            $this->entry($lines);

            self::fail('An unbalanced entry must throw.');
        } catch (UnbalancedJournalEntry $e) {
            return $e->getMessage();
        }
    }
}
