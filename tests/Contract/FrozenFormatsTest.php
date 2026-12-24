<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DateTimeZone;
use EventSauce\Clock\TestClock;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSide;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\JournalSourceType;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\AccountCode;
use JoelButcher\Ledger\Core\Events\AccountingPeriodClosed;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Core\LedgerPayload;
use JoelButcher\Ledger\Core\PostedTransactionCodec;
use JoelButcher\Ledger\Core\Shared\PayloadValues;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\CreditNote;
use JoelButcher\Ledger\Tests\Contract\Fixtures\NamedType;
use JoelButcher\Ledger\Tests\Contract\Fixtures\ReferencedTransaction;
use JoelButcher\Ledger\Tests\Contract\Fixtures\ServiceFee;
use JoelButcher\Ledger\Tests\Contract\Fixtures\TaxableCharge;
use JoelButcher\Ledger\Tests\Contract\Fixtures\TaxLine;
use JoelButcher\Ledger\Tests\Contract\Fixtures\TransferReversal;
use JoelButcher\Ledger\Tests\Contract\Fixtures\UpstreamPackage;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\File;
use Psl\Str;
use Psl\Type;
use Psl\Vec;

/**
 * Every string the ledger writes into storage, pinned.
 *
 * Nothing here may change once released: each value below is in somebody's event
 * store. A failure here means a change would make stored history unreadable or
 * would make new history disagree with old. Fix the change, never the pin.
 *
 * The ledger owns the formats; whoever uses it owns the prefix. The pins use the
 * fictional prefix `acme`.
 *
 * `upstream-ledger-stream.jsonl` and `upstream-transactions.jsonl` hold messages
 * serialized by the code this ledger was extracted from, before the extraction,
 * with only the stored prefix replaced by `acme`. Producing them again, byte for
 * byte, is the proof that the extraction changed no stored format.
 */
#[CoversNothing]
final class FrozenFormatsTest extends TestCase
{
    private const string GOLDEN = __DIR__ . '/Fixtures/upstream-ledger-stream.jsonl';

    private const string GOLDEN_TRANSACTIONS = __DIR__ . '/Fixtures/upstream-transactions.jsonl';

    protected function setUp(): void
    {
        Books::register();
    }

    #[Test]
    public function theLedgerWritesTheUpstreamStreamByteForByte(): void
    {
        $inflector = LedgerClassNames::inflector('acme');
        $clock = new TestClock(new DateTimeZone('UTC'));
        $clock->fixate('2026-02-03 04:05:06.123456', '!Y-m-d H:i:s.u');
        $decorator = new DefaultHeadersDecorator($inflector, $clock);
        $messages = new InMemoryMessageRepository();
        $repository = new EventSourcedAggregateRootRepository(Ledger::class, $messages, null, $decorator, $inflector);

        $id = LedgerId::fromString('ledger-1');
        $ledger = Ledger::open($id);

        $receivable = new AccountReference(AccountType::Asset, 'receivable:acme');
        $sales = new AccountReference(AccountType::Income, 'sales');
        $payable = new AccountReference(AccountType::Liability, 'payable:acme');
        $cost = new AccountReference(AccountType::Expense, 'exchange_cost');
        $cash = new AccountReference(AccountType::Asset, 'cash:eur');
        $returns = new AccountReference(AccountType::ContraIncome, 'returns');

        $sale = JournalSource::fromEvent('sale:inv-1');
        $ledger->recordEntry($sale, JournalEntry::of($sale, Instant::of(1_767_225_600, 500), new Vector([
            JournalLine::debit($receivable, Money::of('120.00', 'GBP')),
            JournalLine::credit($sales, Money::of('100.00', 'GBP')),
            JournalLine::credit($payable, Money::of('20.00', 'GBP')),
            JournalLine::debit($cost, Money::of('5.00', 'EUR')),
            JournalLine::credit($cash, Money::of('5.00', 'EUR')),
        ])))->expect('open');
        $ledger->closePeriod(new AccountingPeriod('2026-01', Instant::of(1_769_904_000)));
        $return = JournalSource::fromEvent('return:inv-1');
        $ledger->recordEntry($return, JournalEntry::of($return, Instant::of(1_770_000_000), new Vector([
            JournalLine::debit($returns, Money::of('25.00', 'GBP')),
            JournalLine::credit($receivable, Money::of('25.00', 'GBP')),
        ])))->expect('open');
        $repository->persist($ledger);

        $serializer = new ConstructingMessageSerializer($inflector);
        $written = [];

        foreach ($messages->retrieveAll($id) as $message) {
            $written[] = json_encode($serializer->serializeMessage($message), JSON_THROW_ON_ERROR);
        }

        $entry = JournalEntry::of(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            Instant::of(1_770_000_100),
            new Vector([
                JournalLine::debit($cash, Money::of('7.50', 'EUR')),
                JournalLine::credit($sales, Money::of('7.50', 'EUR')),
            ]),
        );
        $written[] = json_encode(
            $serializer->serializeMessage($decorator->decorate(new Message(new JournalEntryPosted($entry)))),
            JSON_THROW_ON_ERROR,
        );

        self::assertSame(self::lines(self::GOLDEN), $written);
    }

    #[Test]
    public function everyUpstreamMessageReadsBackAndWritesTheSameBytes(): void
    {
        $serializer = new ConstructingMessageSerializer(LedgerClassNames::inflector('acme'));

        foreach (self::lines(self::GOLDEN) as $line) {
            self::assertSame($line, json_encode(
                $serializer->serializeMessage($serializer->unserializePayload(self::row($line))),
                JSON_THROW_ON_ERROR,
            ));
        }
    }

    /**
     * The upstream package stored richer transaction facts than the ledger's own:
     * an external reference in the middle of the payload, and a tax breakdown only
     * when there is one, which may hold negative tax. Through a codec that mirrors
     * that shape, the ledger writes the same bytes and reads them back unchanged.
     */
    #[Test]
    public function upstreamTransactionFactsAreWrittenAndReadBackByteForByte(): void
    {
        UpstreamPackage::register();

        $inflector = LedgerClassNames::inflector('acme');
        $clock = new TestClock(new DateTimeZone('UTC'));
        $clock->fixate('2026-02-03 04:05:06.123456', '!Y-m-d H:i:s.u');
        $decorator = new DefaultHeadersDecorator($inflector, $clock);
        $serializer = new ConstructingMessageSerializer($inflector);
        $gbp = static fn(string $amount): Money => Money::of($amount, 'GBP');
        $eur = static fn(string $amount): Money => Money::of($amount, 'EUR');

        $facts = [
            new ReferencedTransaction(
                TransactionId::fromString('txn-charge-1'),
                new TaxableCharge(),
                $gbp('120.00'),
                'acme',
                'charge',
                'ch_1',
                new Provenance('payment', 'pay-1'),
                Instant::of(1_770_000_200, 250),
                [new TaxLine('VAT_STD', $gbp('20.00')), new TaxLine('LEVY', $gbp('1.50'))],
            ),
            new ReferencedTransaction(
                TransactionId::fromString('txn-fee-1'),
                new ServiceFee(),
                $gbp('1.80'),
                'acme',
                'fee',
                'fee_1',
                new Provenance('settlement', 'set-1'),
                Instant::of(1_770_000_300),
            ),
            new ReferencedTransaction(
                TransactionId::fromString('txn-credit-1'),
                new CreditNote(),
                $eur('50.00'),
                'internal',
                'credit_note',
                'cn_1',
                new Provenance('customer_balance', 'cb-1'),
                Instant::of(1_770_000_400),
                [new TaxLine('VAT_STD', $eur('10.00')), new TaxLine('VAT_RED', $eur('-2.00'))],
            ),
        ];

        $golden = self::lines(self::GOLDEN_TRANSACTIONS);
        $written = [];

        foreach ($facts as $fact) {
            $written[] = json_encode(
                $serializer->serializeMessage($decorator->decorate(new Message(new TransactionRecorded($fact)))),
                JSON_THROW_ON_ERROR,
            );
        }

        self::assertSame($golden, $written);

        foreach ($golden as $index => $line) {
            $message = $serializer->unserializePayload(self::row($line));
            $event = $message->payload();

            self::assertInstanceOf(TransactionRecorded::class, $event);
            self::assertEquals($facts[$index], $event->transaction);
            self::assertSame($line, json_encode($serializer->serializeMessage($message), JSON_THROW_ON_ERROR));
        }
    }

    #[Test]
    public function theNameTemplatesArePinned(): void
    {
        self::assertSame(
            [
                TransactionRecorded::class => 'acme.ledger.transaction_recorded',
                AccountOpened::class => 'acme.ledger.account_opened',
                JournalEntryPosted::class => 'acme.ledger.journal_entry_posted',
                AccountingPeriodClosed::class => 'acme.ledger.accounting_period_closed',
                LedgerId::class => 'acme.ledger_id',
                Ledger::class => 'acme.ledger',
            ],
            LedgerClassNames::map('acme'),
        );
    }

    #[Test]
    public function theEnumValuesArePinned(): void
    {
        self::assertSame(
            ['asset', 'liability', 'income', 'expense', 'contra_income', 'equity'],
            Vec\map(AccountType::cases(), static fn(AccountType $type): string => $type->value),
        );
        self::assertSame(
            ['debit', 'credit'],
            Vec\map(JournalSide::cases(), static fn(JournalSide $side): string => $side->value),
        );
        self::assertSame(
            ['transaction', 'event'],
            Vec\map(JournalSourceType::cases(), static fn(JournalSourceType $type): string => $type->value),
        );
    }

    #[Test]
    public function theAccountCodeDimensionFormatIsPinned(): void
    {
        self::assertSame('clearing:acme', AccountCode::dimensioned('clearing', 'acme'));
    }

    #[Test]
    public function theValueShapesArePinned(): void
    {
        self::assertSame(
            ['amount' => '1234.50', 'currency' => 'EUR'],
            PayloadValues::money(Money::of('1234.5', 'EUR')),
        );
        self::assertSame(
            ['second' => 1_750_000_000, 'nano' => 7],
            PayloadValues::instant(Instant::of(1_750_000_000, 7)),
        );
        self::assertSame(
            ['type' => 'bank_statement', 'reference' => 'stmt_1'],
            LedgerPayload::provenance(new Provenance('bank_statement', 'stmt_1')),
        );
    }

    #[Test]
    public function theLedgerEventPayloadsArePinned(): void
    {
        $account = new AccountReference(AccountType::ContraIncome, 'returns:acme');
        $entry = JournalEntry::of(JournalSource::fromEvent('return:1'), Instant::of(1_750_000_000, 5), new Vector([
            JournalLine::debit($account, Money::of('3.00', 'GBP')),
            JournalLine::credit(new AccountReference(AccountType::Asset, 'cash'), Money::of('3.00', 'GBP')),
        ]));

        self::assertSame('{"type":"contra_income","code":"returns:acme"}', json_encode(
            new AccountOpened($account)->toPayload(),
            JSON_THROW_ON_ERROR,
        ));
        self::assertSame('{"source":{"type":"event","reference":"return:1"},"occurred_at":{"second":1750000000,"nano":5},'
        . '"lines":[{"account":{"type":"contra_income","code":"returns:acme"},'
        . '"amount":{"amount":"3.00","currency":"GBP"},"side":"debit"},'
        . '{"account":{"type":"asset","code":"cash"},"amount":{"amount":"3.00","currency":"GBP"},"side":"credit"}]}', json_encode(
            new JournalEntryPosted($entry)->toPayload(),
            JSON_THROW_ON_ERROR,
        ));
        self::assertSame('{"label":"2026-01","closes_at":{"second":1769904000,"nano":0}}', json_encode(
            new AccountingPeriodClosed(new AccountingPeriod('2026-01', Instant::of(1_769_904_000)))->toPayload(),
            JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * `reverses` comes last and only on a reversal: the entry pinned above has no
     * such key, and entries stored before it existed read back without one.
     */
    #[Test]
    public function theReversalPayloadIsPinned(): void
    {
        $capital = new AccountReference(AccountType::Equity, 'capital');
        $entry = JournalEntry::of(JournalSource::fromEvent('capital:1'), Instant::of(1_750_000_000), new Vector([
            JournalLine::debit(new AccountReference(AccountType::Asset, 'cash'), Money::of('3.00', 'GBP')),
            JournalLine::credit($capital, Money::of('3.00', 'GBP')),
        ]));
        $reversal = $entry->reversedAs(JournalSource::fromEvent('capital:1:reversed'), Instant::of(1_750_000_001));

        self::assertSame('{"source":{"type":"event","reference":"capital:1:reversed"},'
        . '"occurred_at":{"second":1750000001,"nano":0},'
        . '"lines":[{"account":{"type":"asset","code":"cash"},"amount":{"amount":"3.00","currency":"GBP"},"side":"credit"},'
        . '{"account":{"type":"equity","code":"capital"},"amount":{"amount":"3.00","currency":"GBP"},"side":"debit"}],'
        . '"reverses":{"type":"event","reference":"capital:1"}}', json_encode(
            new JournalEntryPosted($reversal)->toPayload(),
            JSON_THROW_ON_ERROR,
        ));
    }

    #[Test]
    public function theTransactionRecordedPayloadOfThePostedTransactionCodecIsPinned(): void
    {
        $transaction = Books::transfer('txn-1', '42.00', 1_750_000_000, new TransferReversal());

        self::assertSame('{"id":"txn-1","type":"test_transfer_reversal","money":{"amount":"42.00","currency":"GBP"},'
        . '"provenance":{"type":"invoice","reference":"inv_txn-1"},'
        . '"occurred_at":{"second":1750000000,"nano":0}}', json_encode(
            new TransactionRecorded($transaction)->toPayload(),
            JSON_THROW_ON_ERROR,
        ));
    }

    #[Test]
    public function theRegistryGrammarIsPinned(): void
    {
        self::assertSame('x_', TransactionTypeRegistry::APPLICATION_PREFIX);

        $registry = TransactionTypeRegistry::empty()->withApplication(
            new PostedTransactionCodec(),
            new NamedType('x_a_b_c'),
        );

        self::assertInstanceOf(NamedType::class, $registry->named('x_a_b_c'));
    }

    /**
     * @param non-empty-string $file
     *
     * @return list<string>
     */
    private static function lines(string $file): array
    {
        return Vec\filter(Str\split(File\read($file), "\n"), static fn(string $line): bool => $line !== '');
    }

    /**
     * @return array{headers: array<string, mixed>, payload: array<string, mixed>}
     */
    private static function row(string $line): array
    {
        $row = Type\dict(Type\string(), Type\mixed())->coerce(json_decode($line, true, 512, JSON_THROW_ON_ERROR));

        return [
            'headers' => Type\dict(Type\string(), Type\mixed())->coerce($row['headers'] ?? null),
            'payload' => Type\dict(Type\string(), Type\mixed())->coerce($row['payload'] ?? null),
        ];
    }
}
