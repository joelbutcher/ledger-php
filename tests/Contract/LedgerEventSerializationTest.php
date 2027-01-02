<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\Events\AccountingPeriodClosed;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\JsonRoundTripMessageRepository;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransaction;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\RetiredTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\VersionCheckingMessageRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Iter;
use RuntimeException;

#[CoversClass(Ledger::class)]
#[CoversClass(LedgerClassNames::class)]
final class LedgerEventSerializationTest extends TestCase
{
    protected function setUp(): void
    {
        Books::register();
    }

    #[Test]
    public function aRecordedTransactionSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $serializer = new ConstructingMessageSerializer(LedgerClassNames::inflector('acme'));
        $event = new TransactionRecorded(Books::transfer('txn-1'));

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame(
            'acme.ledger.transaction_recorded',
            $serialized['headers'][Header::EVENT_TYPE] ?? null,
            'The stored event type must be the stored name, not the class name.',
        );

        $roundTripped = $serializer->unserializePayload($serialized)->payload();

        self::assertInstanceOf(TransactionRecorded::class, $roundTripped);
        self::assertInstanceOf(PostedTransaction::class, $roundTripped->transaction);
        self::assertTrue($roundTripped->transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($roundTripped->transaction->id->equals(TransactionId::fromString('txn-1')));
    }

    /**
     * A codec owns the whole payload: a key between two the ledger's own codec
     * writes stays where the codec put it, and a key written only when present is
     * left out when absent.
     */
    #[Test]
    public function aFactStoredByItsOwnCodecKeepsItsShapeAndKeyOrder(): void
    {
        $serializer = new ConstructingMessageSerializer(LedgerClassNames::inflector('acme'));
        $bare = $this->memo(null);
        $withFee = $this->memo(Money::of('2.50', 'GBP'));

        $bytes = [
            'id' => 'txn-memo',
            'type' => 'x_memo_transfer',
            'money' => ['amount' => '70.00', 'currency' => 'GBP'],
            'memo' => 'paid early',
            'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
        ];

        foreach ([
            [$bare, $bytes],
            [
                $withFee,
                [
                    ...$bytes,
                    'fee' => [
                        'amount' => '2.50',
                        'currency' => 'GBP',
                    ],
                ],
            ],
        ] as [$transaction, $expected]) {
            /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
            $serialized = $serializer->serializeMessage(new Message(new TransactionRecorded($transaction)));

            self::assertSame($expected, $serialized['payload']);

            $roundTripped = $serializer->unserializePayload($serialized)->payload();

            self::assertInstanceOf(TransactionRecorded::class, $roundTripped);
            self::assertInstanceOf(MemoTransaction::class, $roundTripped->transaction);
            self::assertEquals($transaction, $roundTripped->transaction);
            self::assertSame($expected, $roundTripped->toPayload());
        }
    }

    #[Test]
    public function anAccountingPeriodCloseSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $serializer = new ConstructingMessageSerializer(LedgerClassNames::inflector('acme'));
        $event = new AccountingPeriodClosed(new AccountingPeriod('2026-01', Instant::of(1_767_225_600)));

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame('acme.ledger.accounting_period_closed', $serialized['headers'][Header::EVENT_TYPE] ?? null);

        $roundTripped = $serializer->unserializePayload($serialized)->payload();

        self::assertInstanceOf(AccountingPeriodClosed::class, $roundTripped);
        self::assertSame('2026-01', $roundTripped->period->label);
        self::assertTrue($roundTripped->period->closesAt->isEqualTo(Instant::of(1_767_225_600)));
    }

    /**
     * The whole stream, through a store that keeps JSON, read back into a ledger
     * that still refuses what it refused before it was stored.
     */
    #[Test]
    public function aLedgerStoredAsJsonReplaysIntoTheSameState(): void
    {
        $inflector = LedgerClassNames::inflector('acme');
        $store = new InMemoryMessageRepository();
        $repository = new EventSourcedAggregateRootRepository(
            Ledger::class,
            new JsonRoundTripMessageRepository($store),
            null,
            new DefaultHeadersDecorator($inflector),
            $inflector,
        );

        $ledger = Ledger::open(LedgerId::fromString('ledger-1'));
        $transfer = Books::transfer('txn-1');
        $ledger->recordTransaction($transfer, Books::posted($transfer))->expect('open');
        $memo = $this->memo(Money::of('2.50', 'GBP'));
        $ledger
            ->recordTransaction($memo, JournalEntry::of(
                JournalSource::fromTransaction($memo->id),
                $memo->occurredAt,
                new Vector([
                    JournalLine::debit(Books::cash(), Money::of('72.50', 'GBP')),
                    JournalLine::credit(Books::receivable(), Money::of('70.00', 'GBP')),
                    JournalLine::credit(Books::fees(), Money::of('2.50', 'GBP')),
                ]),
            ))
            ->expect('open');
        $ledger->closePeriod(new AccountingPeriod('2026-01', Instant::of(1_769_904_000)));
        $repository->persist($ledger);

        $replayed = $repository->retrieve(LedgerId::fromString('ledger-1'));

        self::assertInstanceOf(Ledger::class, $replayed);
        self::assertSame(8, $replayed->aggregateRootVersion());

        $transactions = [];

        foreach ($store->retrieveAll(LedgerId::fromString('ledger-1')) as $message) {
            $payload = $message->payload();

            if ($payload instanceof TransactionRecorded) {
                $transactions[] = $payload->transaction;
            }
        }

        self::assertCount(2, $transactions);
        self::assertTrue(Iter\any($transactions, static fn(object $t): bool => $t instanceof MemoTransaction));

        $late = Books::transfer('txn-2');
        $refused = $replayed->recordTransaction($late, Books::posted($late));
        self::assertTrue($refused->isErr(), 'The close survives the round trip, so an earlier entry is refused.');

        $this->expectException(SourceAlreadyPosted::class);
        $this->expectExceptionMessage('has already been recorded');

        $replayed->recordTransaction($transfer, Books::posted($transfer))->expect('open');
    }

    #[Test]
    public function aStoreThatRefusesAVersionTwiceKeepsTheLedgerConsistent(): void
    {
        $store = new VersionCheckingMessageRepository();
        $repository = new EventSourcedAggregateRootRepository(Ledger::class, $store);

        $first = Ledger::open(LedgerId::fromString('ledger-1'));
        $first->closePeriod(new AccountingPeriod('2026-01', Instant::of(1_769_904_000)));
        $repository->persist($first);

        $second = Ledger::open(LedgerId::fromString('ledger-1'));
        $second->closePeriod(new AccountingPeriod('2026-01', Instant::of(1_769_904_000)));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Version conflict on ledger-1@1.');

        $repository->persist($second);
    }

    /**
     * A type retired after a ledger recorded it: the stored books load, still
     * accept new entries.
     */
    #[Test]
    public function aLedgerHoldingAFactOfARetiredTypeStillReplaysAndAcceptsEntries(): void
    {
        $id = LedgerId::fromString('ledger-1');
        $inflector = LedgerClassNames::inflector('acme');
        $repository = new EventSourcedAggregateRootRepository(
            Ledger::class,
            new JsonRoundTripMessageRepository(new InMemoryMessageRepository()),
            null,
            new DefaultHeadersDecorator($inflector),
            $inflector,
        );
        $retired = Books::transfer('txn-1', type: new RetiredTransfer());
        $repository->persistEvents(
            $id,
            4,
            new AccountOpened(Books::cash()),
            new AccountOpened(Books::receivable()),
            new TransactionRecorded($retired),
            new JournalEntryPosted(Books::posted($retired)),
        );

        $ledger = $repository->retrieve($id);
        self::assertSame(4, $ledger->aggregateRootVersion());

        $sale = Books::sale('sale:1');
        $ledger->recordEntry($sale->source, $sale)->expect('open');
        $repository->persist($ledger);

        self::assertSame(6, $repository->retrieve($id)->aggregateRootVersion());
    }

    private function memo(?Money $fee): MemoTransaction
    {
        return new MemoTransaction(
            TransactionId::fromString('txn-memo'),
            new MemoTransfer(),
            Money::of('70.00', 'GBP'),
            'paid early',
            Instant::of(1_750_000_000),
            $fee,
        );
    }
}
