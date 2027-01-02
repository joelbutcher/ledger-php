<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Serialization\PayloadSerializer;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Infra\LedgerPayloadSerializer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\JsonRoundTripMessageRepository;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoCodec;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransaction;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\ShortMemoCodec;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

/** The global registry stores `x_memo_transfer` through {@see MemoCodec}. These ledgers don't. */
#[CoversClass(LedgerPayloadSerializer::class)]
#[CoversClass(EventSourcedLedgerRepository::class)]
#[CoversClass(Ledger::class)]
final class CodecPerLedgerTest extends TestCase
{
    protected function setUp(): void
    {
        Books::register();
    }

    #[Test]
    public function twoLedgersInOneProcessCanStoreATypeDifferently(): void
    {
        $long = self::storedAndLoaded(new MemoCodec());
        $short = self::storedAndLoaded(new ShortMemoCodec());

        self::assertSame('paid early', $long['memo'] ?? null);
        self::assertArrayNotHasKey('m', $long);
        self::assertSame('paid early', $short['m'] ?? null);
        self::assertArrayNotHasKey('memo', $short);
    }

    #[Test]
    public function aLedgerWithItsOwnRegistryRefusesATypeOnlyTheGlobalOneHas(): void
    {
        $ledger = Ledger::open(LedgerId::fromString('books-1'), TransactionTypeRegistry::empty());
        $memo = self::memo();

        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('x_memo_transfer');

        $ledger->recordTransaction($memo, Books::posted($memo))->expect('open');
    }

    #[Test]
    public function aLoadedLedgerChecksAgainstTheRepositorysRegistry(): void
    {
        $ledgers = new EventSourcedLedgerRepository(
            new InMemoryMessageRepository(),
            LedgerClassNames::inflector('acme'),
            types: TransactionTypeRegistry::empty(),
        );
        $memo = self::memo();

        $this->expectException(UnsupportedTransactionType::class);

        $ledgers
            ->retrieve(LedgerId::fromString('books-1'))
            ->recordTransaction($memo, Books::posted($memo))
            ->expect('open');
    }

    /** Otherwise it would store a transaction that its own registry never checked. */
    #[Test]
    public function aRepositoryRefusesALedgerOpenedWithAnotherRegistry(): void
    {
        $types = TransactionTypeRegistry::empty()->withApplication(new ShortMemoCodec(), new MemoTransfer());
        $messages = new InMemoryMessageRepository();
        $inflector = LedgerClassNames::inflector('acme');
        $ledgers = new EventSourcedLedgerRepository($messages, $inflector, types: $types);
        $memo = self::memo();
        $id = LedgerId::fromString('books-1');
        $ledger = Ledger::open($id);
        $ledger->recordTransaction($memo, Books::posted($memo))->expect('open');

        try {
            $ledgers->persist($ledger);
            self::fail('A ledger checked against another registry was saved.');
        } catch (InvariantViolationException $refusal) {
            self::assertSame(
                'Ledger books-1 was opened with another registry of transaction types than this repository. Load it '
                . 'from this repository, or pass the same registry to Ledger::open().',
                $refusal->getMessage(),
            );
        }

        // It still holds its events, so the right repository can save it.
        new EventSourcedLedgerRepository($messages, $inflector)->persist($ledger);
        self::assertSame(4, $ledgers->retrieve($id)->aggregateRootVersion());
    }

    #[Test]
    public function aLedgerOpenedWithTheSameRegistryCanBeSaved(): void
    {
        $types = TransactionTypeRegistry::empty()->withApplication(new ShortMemoCodec(), new MemoTransfer());
        $ledgers = new EventSourcedLedgerRepository(
            new InMemoryMessageRepository(),
            LedgerClassNames::inflector('acme'),
            types: $types,
        );
        $memo = self::memo();
        $id = LedgerId::fromString('books-1');
        $ledger = Ledger::open($id, $types);
        $ledger->recordTransaction($memo, Books::posted($memo))->expect('open');

        $ledgers->persist($ledger);

        self::assertSame(4, $ledgers->retrieve($id)->aggregateRootVersion());
    }

    #[Test]
    public function otherEventsGoToTheOtherSerializer(): void
    {
        $others = new class implements PayloadSerializer {
            /** @return array<string, mixed> */
            public function serializePayload(object $event): array
            {
                return ['class' => $event::class];
            }

            /** @param array<string, mixed> $payload */
            public function unserializePayload(string $className, array $payload): object
            {
                throw new LogicException("Asked to read {$className}.");
            }
        };
        $serializer = new LedgerPayloadSerializer(TransactionTypeRegistry::empty(), $others);

        self::assertSame(['class' => self::class], $serializer->serializePayload($this));

        $this->expectExceptionMessage('Asked to read ' . self::class . '.');

        $serializer->unserializePayload(self::class, []);
    }

    /**
     * Records a transaction and a sale in a ledger of its own, checks that they load again, and answers with the
     * transaction's stored payload.
     *
     * @return array<array-key, mixed>
     */
    private static function storedAndLoaded(TransactionCodec $codec): array
    {
        $types = TransactionTypeRegistry::empty()->withApplication($codec, new MemoTransfer());
        $inflector = LedgerClassNames::inflector('acme');
        $payloads = new LedgerPayloadSerializer($types);
        $messages = new JsonRoundTripMessageRepository(new InMemoryMessageRepository(), $inflector, $payloads);
        $ledgers = new EventSourcedLedgerRepository($messages, $inflector, types: $types);
        $id = LedgerId::fromString('books-1');
        $ledger = $ledgers->retrieve($id);
        $memo = self::memo();
        $sale = Books::sale('sale:1');
        $ledger->recordTransaction($memo, Books::posted($memo))->expect('open');
        $ledger->recordEntry($sale->source, $sale)->expect('open');
        $ledgers->persist($ledger);

        self::assertSame($ledger->aggregateRootVersion(), $ledgers->retrieve($id)->aggregateRootVersion());

        foreach ($messages->retrieveAll($id) as $message) {
            $event = $message->payload();

            if (!$event instanceof TransactionRecorded) {
                continue;
            }

            self::assertEquals($memo, $event->transaction);

            return $payloads->serializePayload($event);
        }

        self::fail('No transaction was stored.');
    }

    private static function memo(): MemoTransaction
    {
        return new MemoTransaction(
            TransactionId::fromString('txn-1'),
            new MemoTransfer(),
            Books::gbp('70.00'),
            'paid early',
            Instant::of(Books::AT),
        );
    }
}
