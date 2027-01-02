<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\LedgerPostingRules;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransaction;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Transfer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;

#[CoversClass(LedgerPostingRules::class)]
final class LedgerPostingRulesTest extends TestCase
{
    // --- the accounting period ---

    #[Test]
    public function anUnclosedLedgerRefusesNothing(): void
    {
        self::assertNull(LedgerPostingRules::periodRefusal(Instant::of(1), null));
    }

    #[Test]
    public function anEntryDatedBeforeTheCloseBoundaryIsRefused(): void
    {
        $refusal = LedgerPostingRules::periodRefusal(Instant::of(1_767_225_599), Instant::of(1_767_225_600));

        self::assertInstanceOf(ClosedAccountingPeriod::class, $refusal);
        self::assertSame(
            'The ledger is closed through 2026-01-01T00:00:00Z and cannot accept an entry dated 2025-12-31T23:59:59Z.',
            $refusal->message(),
        );
    }

    #[Test]
    public function anEntryDatedAtTheCloseBoundaryIsAccepted(): void
    {
        // Exclusive boundary: the first instant of the new period is postable.
        self::assertNull(LedgerPostingRules::periodRefusal(Instant::of(1_767_225_600), Instant::of(1_767_225_600)));
    }

    #[Test]
    public function theFirstCloseOnALedgerAlwaysMovesForward(): void
    {
        LedgerPostingRules::assertCloseMovesForward(new AccountingPeriod('2025-12', Instant::of(1_767_225_600)), null);
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aLaterCloseMovesTheBoundaryForward(): void
    {
        LedgerPostingRules::assertCloseMovesForward(
            new AccountingPeriod('2026-01', Instant::of(1_769_904_000)),
            Instant::of(1_767_225_600),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aCloseThatDoesNotMoveTheBoundaryIsRefused(): void
    {
        // Still a throw: nothing "arrives late" here. Someone issued the same
        // administrative command twice, which is a mistake in the caller.
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'The ledger is already closed through 2026-01-01T00:00:00Z; a close must move forward.',
        );

        LedgerPostingRules::assertCloseMovesForward(
            new AccountingPeriod('2025-12', Instant::of(1_767_225_600)),
            Instant::of(1_767_225_600),
        );
    }

    #[Test]
    public function aCloseThatWouldMoveTheBoundaryBackwardsIsRefused(): void
    {
        $this->expectException(InvariantViolationException::class);

        LedgerPostingRules::assertCloseMovesForward(
            new AccountingPeriod('2025-11', Instant::of(1_764_547_200)),
            Instant::of(1_767_225_600),
        );
    }

    #[Test]
    public function aFactThatMovesAPositiveAmountIsAccepted(): void
    {
        LedgerPostingRules::assertMovesMoney(self::memoOf('0.01'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    #[TestWith(['0.00'])]
    #[TestWith(['-10.00'])]
    public function aFactThatMovesNothingOrLessIsRefused(string $amount): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            "The transaction's amount is GBP {$amount}, and it must be strictly positive: its type says which way "
            . 'the money runs.',
        );

        LedgerPostingRules::assertMovesMoney(self::memoOf($amount));
    }

    private static function memoOf(string $amount): MemoTransaction
    {
        return new MemoTransaction(
            TransactionId::fromString('txn-1'),
            new MemoTransfer(),
            Money::of($amount, 'GBP'),
            'a memo',
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function assertPostsTransactionPassesForAMatchingEntry(): void
    {
        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            ],
        ));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertPostsTransactionThrowsWhenTheEntryBelongsToAnotherTransaction(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry does not belong to the transaction being recorded.');

        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-2')),
            [
                JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            ],
        ));
    }

    #[Test]
    public function assertPostsTransactionThrowsWhenTheTimestampDiffers(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry timestamp does not match the transaction.');

        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            ],
            Instant::of(1_750_000_001),
        ));
    }

    #[Test]
    public function assertPostsTransactionThrowsWhenALinePostsAnotherCurrency(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry posts a currency other than the transaction currency.');

        // A multi-currency entry that balances independently per currency, so it is a
        // valid JournalEntry, but its USD lines are alien to the GBP transaction.
        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
                JournalLine::debit($this->receivable(), Money::of('10.00', 'USD')),
                JournalLine::credit($this->revenue(), Money::of('10.00', 'USD')),
            ],
        ));
    }

    #[Test]
    public function assertPostsTransactionThrowsWhenTheDebitTotalDoesNotMatchTheAmount(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry total does not match the transaction amount.');

        // Balances internally (50 = 50) but the transaction is only 42.00.
        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('50.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('50.00', 'GBP')),
            ],
        ));
    }

    #[Test]
    public function assertPostsTransactionAcceptsAnAmountSplitAcrossSeveralLinesOnEachSide(): void
    {
        // A fee-netted posting: 42.00 receivable debited as 40.00 + 2.00, credited as 30.00 + 12.00.
        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('40.00', 'GBP')),
                JournalLine::debit($this->receivable(), Money::of('2.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('30.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('12.00', 'GBP')),
            ],
        ));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertPostsTransactionThrowsWhenTheEntryPostsLessThanTheAmount(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry total does not match the transaction amount.');

        // Balances internally (21 = 21) but the transaction is 42.00.
        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('21.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('21.00', 'GBP')),
            ],
        ));
    }

    // --- a fact whose sides total more than its amount ---

    /**
     * Each side moves what {@see \JoelButcher\Ledger\Contracts\Transaction::amountPerSide()}
     * says, not the amount: 70.00 plus the 2.50 fee it also owes.
     */
    #[Test]
    public function aFactPostsWhatItSaysEachSideMoves(): void
    {
        LedgerPostingRules::assertPostsTransaction($this->transferWithAFee(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('72.50', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('70.00', 'GBP')),
                JournalLine::credit($this->feesOwed(), Money::of('2.50', 'GBP')),
            ],
        ));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aFactWhoseSidesTotalMoreCannotBePostedAsItsAmountAlone(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry total does not match the transaction amount.');

        // Balanced and for the right amount, but it drops the fee the fact says each
        // side also moves.
        LedgerPostingRules::assertPostsTransaction($this->transferWithAFee(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('70.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('70.00', 'GBP')),
            ],
        ));
    }

    /** The numbers agree, so only the currency can tell the two apart. */
    #[Test]
    public function aFactWhoseSidesMoveAnotherCurrencyIsRefused(): void
    {
        $fact = new readonly class($this->transaction()) implements Transaction {
            public function __construct(
                private PostedTransaction $posted,
            ) {}

            public function id(): TransactionId
            {
                return $this->posted->id();
            }

            public function type(): TransactionType
            {
                return $this->posted->type();
            }

            public function money(): Money
            {
                return $this->posted->money();
            }

            public function occurredAt(): Instant
            {
                return $this->posted->occurredAt();
            }

            public function amountPerSide(): Money
            {
                return Money::of($this->posted->money()->getAmount(), 'EUR');
            }
        };

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry total does not match the transaction amount.');

        LedgerPostingRules::assertPostsTransaction($fact, $this->entry(JournalSource::fromTransaction($fact->id()), [
            JournalLine::debit($this->receivable(), $fact->money()),
            JournalLine::credit($this->revenue(), $fact->money()),
        ]));
    }

    #[Test]
    public function assertBacksEventSourcePassesForAMatchingEventSource(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');

        LedgerPostingRules::assertBacksEventSource($source, $this->entry($source, [
            JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
        ]));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertBacksEventSourceThrowsForATransactionSource(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('Transaction-backed entries must be recorded through recordTransaction().');

        $source = JournalSource::fromTransaction(TransactionId::fromString('txn-1'));

        LedgerPostingRules::assertBacksEventSource($source, $this->entry($source, [
            JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
        ]));
    }

    #[Test]
    public function assertBacksEventSourceThrowsWhenTheEntryBelongsToAnotherSource(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry does not belong to the supplied source.');

        LedgerPostingRules::assertBacksEventSource(
            JournalSource::fromEvent('acme.sale.agreed:sale-1'),
            $this->entry(JournalSource::fromEvent('acme.sale.agreed:sale-2'), [
                JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            ]),
        );
    }

    // --- amounts read back from storage ---

    #[Test]
    public function anEntryAtTheStandardScaleOfEachCurrencyReadsBack(): void
    {
        LedgerPostingRules::assertAmountsReadBack($this->entry(JournalSource::fromEvent('sale-1'), [
            JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            JournalLine::debit($this->receivable(), Money::of('500', 'JPY')),
            JournalLine::credit($this->revenue(), Money::of('500', 'JPY')),
        ]));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function anEntryWithOneAmountThatWouldNotReadBackIsRefused(): void
    {
        $amount = Money::of('1.2345', new Currency('GBP', 826, 'Pound Sterling', 4));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'The journal entry posts GBP 1.2345, which would not read back from storage as the same amount. '
            . 'Use the ISO currency at its standard number of decimals.',
        );

        // The sound line comes first, so the check must look past it.
        LedgerPostingRules::assertAmountsReadBack($this->entry(JournalSource::fromEvent('sale-1'), [
            JournalLine::debit($this->receivable(), Money::of('5.00', 'EUR')),
            JournalLine::credit($this->revenue(), Money::of('5.00', 'EUR')),
            JournalLine::debit($this->receivable(), $amount),
            JournalLine::credit($this->revenue(), $amount),
        ]));
    }

    private function transaction(): PostedTransaction
    {
        return new PostedTransaction(
            TransactionId::fromString('txn-1'),
            new Transfer(),
            Money::of('42.00', 'GBP'),
            new Provenance('invoice', 'inv_1'),
            Instant::of(1_750_000_000),
        );
    }

    private function transferWithAFee(): MemoTransaction
    {
        return new MemoTransaction(
            TransactionId::fromString('txn-1'),
            new MemoTransfer(),
            Money::of('70.00', 'GBP'),
            'with a fee',
            Instant::of(1_750_000_000),
            Money::of('2.50', 'GBP'),
        );
    }

    /**
     * @param list<JournalLine> $lines
     */
    private function entry(JournalSource $source, array $lines, ?Instant $occurredAt = null): JournalEntry
    {
        return JournalEntry::of($source, $occurredAt ?? Instant::of(1_750_000_000), new Vector($lines));
    }

    private function receivable(): AccountReference
    {
        return new AccountReference(AccountType::Asset, 'receivable');
    }

    private function revenue(): AccountReference
    {
        return new AccountReference(AccountType::Income, 'revenue');
    }

    private function feesOwed(): AccountReference
    {
        return new AccountReference(AccountType::Liability, 'fees_owed');
    }
}
