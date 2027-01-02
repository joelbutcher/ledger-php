<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSide;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\TransactionId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;

#[CoversClass(JournalEntry::class)]
final class JournalEntryReversalTest extends TestCase
{
    #[Test]
    public function aReversalFlipsEverySideAndKeepsEveryAmount(): void
    {
        $reversal = $this->sale()->reversedAs(JournalSource::fromEvent('sale-1.cancelled'), Instant::of(1_750_000_500));

        self::assertSame(3, $reversal->lines->count(), 'A reversal has the same lines, the other way round.');

        self::assertSame(JournalSide::Credit, $reversal->lines->at(0)->side);
        self::assertSame('receivable', $reversal->lines->at(0)->account->code);
        self::assertTrue($reversal->lines->at(0)->amount->isEqualTo(Money::of('120.00', 'GBP')));

        self::assertSame(JournalSide::Debit, $reversal->lines->at(1)->side);
        self::assertSame('revenue', $reversal->lines->at(1)->account->code);

        self::assertSame(JournalSide::Debit, $reversal->lines->at(2)->side);
        self::assertSame('tax_liability:VAT_STD', $reversal->lines->at(2)->account->code);
    }

    #[Test]
    public function aReversalCarriesItsOwnSourceAndItsOwnTimestamp(): void
    {
        // The reversal is a new posting on the date it was decided, not a rewrite
        // of the original: the ledger records one entry per source, and history is
        // corrected by adding to it.
        $source = JournalSource::fromEvent('sale-1.cancelled');
        $reversal = $this->sale()->reversedAs($source, Instant::of(1_750_000_500));

        self::assertTrue($reversal->source->equals($source));
        self::assertTrue($reversal->occurredAt->isEqualTo(Instant::of(1_750_000_500)));
    }

    #[Test]
    public function aReversalNamesTheEntryItReverses(): void
    {
        $sale = $this->sale();
        $reversal = $sale->reversedAs(JournalSource::fromEvent('sale-1.cancelled'), Instant::of(1_750_000_500));

        self::assertNull($sale->reverses);
        self::assertEquals(JournalSource::fromEvent('sale-1.agreed'), $reversal->reverses);
    }

    /**
     * A partial correction is not a mirror image, so it is built by hand, and it
     * can carry the same link.
     */
    #[Test]
    public function anEntryBuiltByHandMayNameTheEntryItReverses(): void
    {
        $partial = JournalEntry::of(
            JournalSource::fromEvent('sale-1.part_cancelled'),
            Instant::of(1_750_000_500),
            new Vector([
                JournalLine::debit($this->account('revenue', AccountType::Income), $this->gbp('10.00')),
                JournalLine::credit($this->account('receivable', AccountType::Asset), $this->gbp('10.00')),
            ]),
            $this->sale()->source,
        );

        self::assertEquals(JournalSource::fromEvent('sale-1.agreed'), $partial->reverses);
    }

    #[Test]
    public function reversingTwiceReturnsToTheOriginalPosting(): void
    {
        $original = $this->sale();
        $back = $original->reversedAs(JournalSource::fromEvent('a'), Instant::of(1))->reversedAs(
            JournalSource::fromEvent('b'),
            Instant::of(2),
        );

        foreach ($original->lines as $index => $line) {
            self::assertSame($line->side, $back->lines->at($index)->side);
            self::assertSame($line->account->code, $back->lines->at($index)->account->code);
        }
    }

    #[Test]
    public function anEntryCannotBeItsOwnReversal(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('A reversing entry must carry its own source, not the source it reverses.');

        $this->sale()->reversedAs(JournalSource::fromEvent('sale-1.agreed'), Instant::of(1_750_000_500));
    }

    #[Test]
    public function aTransactionBackedEntryReversesUnderItsOwnTransaction(): void
    {
        $entry = JournalEntry::of(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            Instant::of(1_750_000_000),
            new Vector([
                JournalLine::debit($this->account('clearing:acme', AccountType::Asset), $this->gbp('90.00')),
                JournalLine::credit($this->account('receivable', AccountType::Asset), $this->gbp('90.00')),
            ]),
        );

        $reversal = $entry->reversedAs(
            JournalSource::fromTransaction(TransactionId::fromString('txn-2')),
            Instant::of(1_750_000_500),
        );

        self::assertTrue($reversal->source->isTransaction());
        self::assertSame(JournalSide::Credit, $reversal->lines->at(0)->side);
    }

    private function sale(): JournalEntry
    {
        return JournalEntry::of(JournalSource::fromEvent('sale-1.agreed'), Instant::of(1_750_000_000), new Vector([
            JournalLine::debit($this->account('receivable', AccountType::Asset), $this->gbp('120.00')),
            JournalLine::credit($this->account('revenue', AccountType::Income), $this->gbp('100.00')),
            JournalLine::credit($this->account('tax_liability:VAT_STD', AccountType::Liability), $this->gbp('20.00')),
        ]));
    }

    private function account(string $code, AccountType $type): AccountReference
    {
        return new AccountReference($type, $code);
    }

    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }
}
