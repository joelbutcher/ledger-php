<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\LedgerPayload;
use JoelButcher\Ledger\Tests\Unit\Fixtures\Origin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Type\Exception\CoercionException;
use Psl\Vec;
use ValueError;

#[CoversClass(LedgerPayload::class)]
final class LedgerPayloadTest extends TestCase
{
    #[Test]
    public function anAccountingPeriodRoundTripsThroughItsWireShape(): void
    {
        $period = new AccountingPeriod('2026-01', Instant::of(1_767_225_600));

        self::assertSame(
            ['label' => '2026-01', 'closes_at' => ['second' => 1_767_225_600, 'nano' => 0]],
            LedgerPayload::accountingPeriod($period),
        );

        $decoded = LedgerPayload::accountingPeriodFrom(LedgerPayload::accountingPeriod($period));

        self::assertSame('2026-01', $decoded->label);
        self::assertTrue($decoded->closesAt->isEqualTo($period->closesAt));
    }

    #[Test]
    public function anAccountingPeriodWithNoLabelIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        LedgerPayload::accountingPeriodFrom(['closes_at' => ['second' => 1, 'nano' => 0]]);
    }

    #[Test]
    public function provenanceEncodesToItsWireShapeAndBack(): void
    {
        $provenance = new Provenance(Origin::BankStatement, 'stmt_9');

        self::assertSame(['type' => 'bank_statement', 'reference' => 'stmt_9'], LedgerPayload::provenance($provenance));
        self::assertTrue(LedgerPayload::provenanceFrom(LedgerPayload::provenance($provenance))->equals($provenance));
    }

    #[Test]
    public function provenanceWithNoTypeIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        LedgerPayload::provenanceFrom(['reference' => 'stmt_9']);
    }

    #[Test]
    public function provenanceWithNoReferenceIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        LedgerPayload::provenanceFrom(['type' => 'invoice']);
    }

    #[Test]
    public function accountReferenceEncodesToItsWireShapeAndBack(): void
    {
        $account = new AccountReference(AccountType::ContraIncome, 'returns');

        self::assertSame(['type' => 'contra_income', 'code' => 'returns'], LedgerPayload::accountReference($account));
        self::assertTrue(LedgerPayload::accountReferenceFrom(LedgerPayload::accountReference($account))->equals(
            $account,
        ));
    }

    #[Test]
    public function anAccountOfAnUnknownTypeIsRefused(): void
    {
        $this->expectException(ValueError::class);

        LedgerPayload::accountReferenceFrom(['type' => 'mystery', 'code' => 'capital']);
    }

    #[Test]
    public function anAccountWithNoCodeIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        LedgerPayload::accountReferenceFrom(['type' => 'asset']);
    }

    #[Test]
    public function aDebitLineEncodesToItsWireShapeAndBack(): void
    {
        $line = JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of('42.00', 'GBP'));

        self::assertSame(
            [
                'account' => ['type' => 'asset', 'code' => 'receivable'],
                'amount' => ['amount' => '42.00', 'currency' => 'GBP'],
                'side' => 'debit',
            ],
            LedgerPayload::journalLine($line),
        );

        $rebuilt = LedgerPayload::journalLineFrom(LedgerPayload::journalLine($line));
        self::assertTrue($rebuilt->isDebit());
        self::assertSame('receivable', $rebuilt->account->code);
        self::assertTrue($rebuilt->amount->isEqualTo(Money::of('42.00', 'GBP')));
    }

    #[Test]
    public function aCreditLineRoundTripsPreservingItsSide(): void
    {
        $line = JournalLine::credit(new AccountReference(AccountType::Income, 'sales'), Money::of('42.00', 'GBP'));

        self::assertSame('credit', LedgerPayload::journalLine($line)['side']);
        self::assertTrue(LedgerPayload::journalLineFrom(LedgerPayload::journalLine($line))->isCredit());
    }

    #[Test]
    public function aLineOnAnUnknownSideIsRefused(): void
    {
        $this->expectException(ValueError::class);

        LedgerPayload::journalLineFrom([
            'account' => ['type' => 'asset', 'code' => 'receivable'],
            'amount' => ['amount' => '42.00', 'currency' => 'GBP'],
            'side' => 'both',
        ]);
    }

    #[Test]
    public function aLineWithNoSideIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        LedgerPayload::journalLineFrom([
            'account' => ['type' => 'asset', 'code' => 'receivable'],
            'amount' => ['amount' => '42.00', 'currency' => 'GBP'],
        ]);
    }

    #[Test]
    public function aTransactionSourceEncodesToItsWireShapeAndBack(): void
    {
        $source = JournalSource::fromTransaction(TransactionId::fromString('txn-1'));

        self::assertSame(['type' => 'transaction', 'reference' => 'txn-1'], LedgerPayload::journalSource($source));

        $rebuilt = LedgerPayload::journalSourceFrom(LedgerPayload::journalSource($source));
        self::assertTrue($rebuilt->equals($source));
        self::assertTrue($rebuilt->isTransaction());
    }

    #[Test]
    public function anEventSourceEncodesToItsWireShapeAndBack(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');

        self::assertSame(
            ['type' => 'event', 'reference' => 'acme.sale.agreed:sale-1'],
            LedgerPayload::journalSource($source),
        );

        $rebuilt = LedgerPayload::journalSourceFrom(LedgerPayload::journalSource($source));
        self::assertTrue($rebuilt->equals($source));
        self::assertFalse($rebuilt->isTransaction());
    }

    #[Test]
    public function aSourceWithNoReferenceIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        LedgerPayload::journalSourceFrom(['type' => 'event']);
    }

    #[Test]
    public function aSourceWithNoTypeIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        LedgerPayload::journalSourceFrom(['reference' => 'x']);
    }

    #[Test]
    public function aBalancedMultiLineEntryRoundTrips(): void
    {
        $entry = JournalEntry::of(
            JournalSource::fromEvent('acme.sale.agreed:sale-1'),
            Instant::of(1_750_000_000),
            new Vector([
                JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of('100.00', 'GBP')),
                JournalLine::credit(new AccountReference(AccountType::Income, 'sales'), Money::of('99.99', 'GBP')),
                JournalLine::credit(new AccountReference(AccountType::Income, 'sales'), Money::of('0.01', 'GBP')),
            ]),
        );

        $rebuilt = LedgerPayload::journalEntryFrom(LedgerPayload::journalEntry($entry));

        self::assertTrue($rebuilt->source->equals(JournalSource::fromEvent('acme.sale.agreed:sale-1')));
        self::assertTrue($rebuilt->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertCount(3, $rebuilt->lines);
        self::assertTrue($rebuilt->lines->at(0)->isDebit());
        self::assertSame('receivable', $rebuilt->lines->at(0)->account->code);
        self::assertTrue($rebuilt->lines->at(2)->amount->isEqualTo(Money::of('0.01', 'GBP')));
    }

    #[Test]
    public function aReversalStoresTheSourceItReversesAfterItsLines(): void
    {
        $sale = JournalEntry::of(JournalSource::fromEvent('sale-1'), Instant::of(1_750_000_000), new Vector([
            JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of('5.00', 'GBP')),
            JournalLine::credit(new AccountReference(AccountType::Income, 'sales'), Money::of('5.00', 'GBP')),
        ]));
        $reversal = $sale->reversedAs(JournalSource::fromEvent('sale-1:reversed'), Instant::of(1_750_000_100));

        self::assertSame(['source', 'occurred_at', 'lines'], Vec\keys(LedgerPayload::journalEntry($sale)));

        $stored = LedgerPayload::journalEntry($reversal);

        self::assertSame(['source', 'occurred_at', 'lines', 'reverses'], Vec\keys($stored));
        self::assertSame(['type' => 'event', 'reference' => 'sale-1'], $stored['reverses'] ?? null);
        self::assertEquals($sale->source, LedgerPayload::journalEntryFrom($stored)->reverses);
        self::assertNull(LedgerPayload::journalEntryFrom(LedgerPayload::journalEntry($sale))->reverses);
    }

    #[Test]
    public function anEntryWithNoLinesKeyIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        LedgerPayload::journalEntryFrom([
            'source' => ['type' => 'event', 'reference' => 'x'],
            'occurred_at' => ['second' => 1, 'nano' => 0],
        ]);
    }

    #[Test]
    public function aPayloadThatIsNotAnObjectIsRefused(): void
    {
        $this->expectException(CoercionException::class);

        LedgerPayload::accountReferenceFrom('asset:cash');
    }
}
