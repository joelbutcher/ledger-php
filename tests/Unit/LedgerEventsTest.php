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
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\Events\AccountingPeriodClosed;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Transfer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;

#[CoversClass(TransactionRecorded::class)]
#[CoversClass(AccountOpened::class)]
#[CoversClass(AccountingPeriodClosed::class)]
#[CoversClass(JournalEntryPosted::class)]
final class LedgerEventsTest extends TestCase
{
    protected function setUp(): void
    {
        Books::register();
    }

    #[Test]
    public function transactionRecordedRoundTripsThroughItsCodec(): void
    {
        $event = new TransactionRecorded(Books::transfer('txn-1'));

        self::assertSame(
            [
                'id' => 'txn-1',
                'type' => 'test_transfer',
                'money' => ['amount' => '42.00', 'currency' => 'GBP'],
                'provenance' => ['type' => 'invoice', 'reference' => 'inv_txn-1'],
                'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
            $event->toPayload(),
        );

        $rebuilt = TransactionRecorded::fromPayload($event->toPayload());

        self::assertInstanceOf(PostedTransaction::class, $rebuilt->transaction);
        self::assertTrue($rebuilt->transaction->equals(Books::transfer('txn-1')));
        self::assertInstanceOf(Transfer::class, $rebuilt->transaction->type);
        self::assertTrue($rebuilt->transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
    }

    #[Test]
    public function accountingPeriodClosedRoundTripsThroughItsPayload(): void
    {
        $event = new AccountingPeriodClosed(new AccountingPeriod('2026-01', Instant::of(1_767_225_600)));

        self::assertSame(
            ['label' => '2026-01', 'closes_at' => ['second' => 1_767_225_600, 'nano' => 0]],
            $event->toPayload(),
        );

        $rebuilt = AccountingPeriodClosed::fromPayload($event->toPayload());

        self::assertSame('2026-01', $rebuilt->period->label);
        self::assertTrue($rebuilt->period->closesAt->isEqualTo(Instant::of(1_767_225_600)));
    }

    #[Test]
    public function accountOpenedRoundTripsThroughItsPayload(): void
    {
        $event = new AccountOpened(new AccountReference(AccountType::Asset, 'clearing:acme'));

        self::assertSame(['type' => 'asset', 'code' => 'clearing:acme'], $event->toPayload());

        $rebuilt = AccountOpened::fromPayload($event->toPayload());
        self::assertTrue($rebuilt->account->equals(new AccountReference(AccountType::Asset, 'clearing:acme')));
    }

    #[Test]
    public function journalEntryPostedRoundTripsThroughItsPayload(): void
    {
        $event = new JournalEntryPosted($this->entry());

        self::assertSame(
            [
                'source' => ['type' => 'transaction', 'reference' => 'txn-1'],
                'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
                'lines' => [
                    [
                        'account' => ['type' => 'asset', 'code' => 'receivable'],
                        'amount' => ['amount' => '42.00', 'currency' => 'GBP'],
                        'side' => 'debit',
                    ],
                    [
                        'account' => ['type' => 'income', 'code' => 'sales'],
                        'amount' => ['amount' => '42.00', 'currency' => 'GBP'],
                        'side' => 'credit',
                    ],
                ],
            ],
            $event->toPayload(),
        );

        $rebuilt = JournalEntryPosted::fromPayload($event->toPayload());
        self::assertTrue(
            $rebuilt->entry->source->equals(JournalSource::fromTransaction(TransactionId::fromString('txn-1'))),
        );
        self::assertCount(2, $rebuilt->entry->lines);
        self::assertTrue($rebuilt->entry->lines->at(0)->isDebit());
        self::assertSame('receivable', $rebuilt->entry->lines->at(0)->account->code);
    }

    private function entry(): JournalEntry
    {
        return JournalEntry::of(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            Instant::of(1_750_000_000),
            new Vector([
                JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of('42.00', 'GBP')),
                JournalLine::credit(new AccountReference(AccountType::Income, 'sales'), Money::of('42.00', 'GBP')),
            ]),
        );
    }
}
