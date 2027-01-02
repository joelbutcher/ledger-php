<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\Snapshotting\AggregateRootWithSnapshotting;
use EventSauce\EventSourcing\Snapshotting\InMemorySnapshotRepository;
use EventSauce\EventSourcing\Snapshotting\Snapshot;
use EventSauce\EventSourcing\Snapshotting\SnapshotRepository;
use EventSauce\EventSourcing\UnableToReconstituteAggregateRoot;
use Generator;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\EntryAlreadyReversed;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Contracts\UnreadableLedgerSnapshot;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use JoelButcher\Ledger\Core\Corrections;
use JoelButcher\Ledger\Core\EventIdentity;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\LedgerSnapshotState;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\JsonSnapshotRepository;
use JoelButcher\Ledger\Tests\Contract\Fixtures\RewritingMessageRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;
use Psl\Str;
use RuntimeException;

#[CoversClass(Ledger::class)]
#[CoversClass(EventSourcedLedgerRepository::class)]
#[CoversClass(LedgerSnapshotState::class)]
#[CoversClass(EventIdentity::class)]
#[CoversClass(Corrections::class)]
#[CoversClass(UnreadableLedgerSnapshot::class)]
final class LedgerSnapshotTest extends TestCase
{
    private InMemoryMessageRepository $messages;

    private JsonSnapshotRepository $snapshots;

    private EventSourcedLedgerRepository $ledgers;

    protected function setUp(): void
    {
        Books::register();
        $this->messages = new InMemoryMessageRepository();
        $this->snapshots = new JsonSnapshotRepository();
        $this->ledgers = self::repository($this->messages, $this->snapshots);
    }

    #[Test]
    public function aLedgerCanBeSnapshotted(): void
    {
        self::assertInstanceOf(AggregateRootWithSnapshotting::class, Ledger::open(self::id()));
    }

    /** The snapshot alone, then with events after it, and then a snapshot made from a snapshot. */
    #[Test]
    public function aLedgerFromASnapshotIsTheSameAsOneReplayed(): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());
        self::assertEquals($this->replayed(), $this->ledgers->retrieve(self::id()));

        $this->post(Books::sale('sale:3', at: Books::AT + 200));
        self::assertEquals($this->replayed(), $this->ledgers->retrieve(self::id()));

        $this->ledgers->storeSnapshot(self::id());
        self::assertEquals($this->replayed(), $this->ledgers->retrieve(self::id()));
    }

    #[Test]
    public function onlyTheEventsAfterTheSnapshotAreReplayed(): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());
        $version = $this->replayed()->aggregateRootVersion();

        // An event that could never be replayed, in place of all but the one the snapshot was taken at.
        $rest = new InMemoryMessageRepository();

        foreach ($this->messages->retrieveAll(self::id()) as $message) {
            $rest->persist(
                $message->aggregateVersion() === $version
                    ? $message
                    : new Message(
                        new AccountOpened(new AccountReference(AccountType::Equity, Books::cash()->code)),
                        $message->headers(),
                    ),
            );
        }

        $loaded = self::repository($rest, $this->snapshots)->retrieve(self::id());

        self::assertEquals($this->replayed(), $loaded);
    }

    #[Test]
    public function aLedgerFromASnapshotStillRefusesARepeat(): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());

        $this->expectException(SourceAlreadyPosted::class);

        $this->post(Books::sale('sale:1'));
    }

    #[Test]
    public function aLedgerFromASnapshotStillRefusesASecondReversal(): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());
        $source = JournalSource::fromEvent('cancellation:1');

        $this->expectException(EntryAlreadyReversed::class);

        $this->ledgers
            ->retrieve(self::id())
            ->reverse(Books::sale('sale:1'), $source, Instant::of(Books::AT + 200))
            ->expect('open');
    }

    #[Test]
    public function aLedgerFromASnapshotUsesTheRepositorysRegistry(): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());
        $ledgers = self::repository($this->messages, $this->snapshots, TransactionTypeRegistry::empty());
        $transfer = Books::transfer('txn-9', at: Books::AT + 200);

        $this->expectException(UnsupportedTransactionType::class);

        $ledgers->retrieve(self::id())->recordTransaction($transfer, Books::posted($transfer))->expect('open');
    }

    /**
     * The state a released version writes. If this fails, raise {@see LedgerSnapshotState::VERSION} as well as
     * changing it here: an application may hold snapshots in the old shape.
     */
    #[Test]
    public function theStoredStateOnlyChangesWithItsVersion(): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());

        [$version, $state] = $this->snapshots->rows['books-1'] ?? [0, ''];

        self::assertSame(11, $version);
        self::assertStringEndsWith(
            ',"ledger":{"version":1,"posted_sources":{"event:sale:1":"19d47c6dff01fc4b4c47595ac5ab153d","transaction:txn-1":"69926466dcc8deb3b76a6f77fd1df4ec","event:refund:1":"72fce05a19079b0dbc6bb7cbb2eb73af996dcf6a2c631e79afa7ea8dfe88397b","event:sale:2":"42438a33849ce54c284bf7959f1e2995d6336803da83676e4863776c73182cc8"},"opened_accounts":[{"type":"asset","code":"receivable:acme"},{"type":"income","code":"sales"},{"type":"asset","code":"cash"},{"type":"asset","code":"1000"},{"type":"income","code":"4000"}],"closed_through":{"second":1750000100,"nano":5},"corrections":{"event:sale:1":[{"source":{"type":"event","reference":"refund:1"},"in_full":true}],"event:sale:0":[{"source":{"type":"event","reference":"sale:2"},"in_full":false}]}}}',
            $state,
        );
    }

    #[Test]
    #[DataProvider('unusableStates')]
    public function aStateThatCannotBeReadIsReplayedInstead(string $state): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());
        [$version, $stored] = $this->snapshots->rows['books-1'] ?? [0, ''];
        $takenAt = Str\before($stored, ',"ledger"') ?? '';
        $this->snapshots->rows['books-1'] = [$version, "{$takenAt},\"ledger\":{$state}}"];

        self::assertEquals($this->replayed(), $this->ledgers->retrieve(self::id()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableStates(): iterable
    {
        $rest = '"posted_sources":{},"opened_accounts":[],"closed_through":null';

        yield 'another version' => ['{"version":2,' . $rest . ',"corrections":[]}'];
        yield 'no version' => ['{' . $rest . ',"corrections":[]}'];
        yield 'not an array' => ['null'];
        yield 'an unknown account type' => [
            '{"version":1,"posted_sources":{},"opened_accounts":[{"type":"gold","code":"cash"}],'
                . '"closed_through":null,"corrections":[]}',
        ];
        yield 'no corrections' => ['{"version":1,' . $rest . '}'];
        yield 'no closing date' => ['{"version":1,"posted_sources":{},"opened_accounts":[],"corrections":[]}'];
        yield 'a correction that says too little' => [
            '{"version":1,' . $rest . ',"corrections":{"event:a":[{"source":{"type":"event","reference":"b"}}]}}',
        ];
    }

    #[Test]
    public function aStateThatCannotBeReadIsRefusedOutsideTheRepository(): void
    {
        $this->expectException(UnreadableLedgerSnapshot::class);
        $this->expectExceptionMessage('This ledger snapshot cannot be read: It has no "closed_through".');

        Ledger::reconstituteFromSnapshotAndEvents(new Snapshot(self::id(), 1, ['version' => 1]), self::noEvents());
    }

    /** The state itself is not what the repository stored, such as a row that was cut short. */
    #[Test]
    #[DataProvider('unusableRows')]
    public function aRowThatIsNotASnapshotIsReplayedInstead(string $row): void
    {
        $this->fillTheBooks();
        $this->snapshots->rows['books-1'] = [$this->replayed()->aggregateRootVersion(), $row];

        self::assertEquals($this->replayed(), $this->ledgers->retrieve(self::id()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableRows(): iterable
    {
        yield 'nothing' => ['null'];
        yield 'a list' => ['[1]'];
        yield 'no event' => ['{"ledger":{}}'];
        yield 'another event' => ['{"taken_at":"0","ledger":{}}'];
    }

    #[Test]
    public function aSnapshotWithoutALedgerIsReplayedInstead(): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());
        [$version, $stored] = $this->snapshots->rows['books-1'] ?? [0, ''];
        $this->snapshots->rows['books-1'] = [$version, Str\replace($stored, '"ledger"', '"other"')];

        self::assertEquals($this->replayed(), $this->ledgers->retrieve(self::id()));
    }

    /**
     * Taken in a transaction that was then rolled back. The next posting gets the same version, so only the
     * event itself shows that the snapshot is of books that never were.
     */
    #[Test]
    public function aSnapshotOfARolledBackPostingIsNotUsed(): void
    {
        $this->post(Books::sale('sale:1'));
        $committed = iterator_to_array($this->messages->retrieveAll(self::id()), false);
        $lost = Books::sale('sale:2', '5.00');
        $this->post($lost);
        $this->ledgers->storeSnapshot(self::id());

        $this->messages = new InMemoryMessageRepository();
        $this->messages->persist(...$committed);
        $kept = Books::sale('sale:3', '7.00');
        self::repository($this->messages)->persistEvents(self::id(), 4, new JournalEntryPosted($kept));
        $this->ledgers = self::repository($this->messages, $this->snapshots);

        $ledger = $this->ledgers->retrieve(self::id());

        self::assertEquals($this->replayed(), $ledger);
        self::assertTrue($ledger->recordEntry($lost->source, $lost)->isOk(), 'sale:2 was never stored.');

        $this->expectException(SourceAlreadyPosted::class);

        $this->post($kept);
    }

    /** The books are what the events say. A new snapshot must not repeat what was wrong with the last one. */
    #[Test]
    public function aNewSnapshotIsMadeFromTheEvents(): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());
        $right = $this->snapshots->rows;
        [$version, $stored] = $right['books-1'] ?? [0, ''];
        $this->snapshots->rows['books-1'] = [$version, Str\replace($stored, '"code":"cash"', '"code":"till"')];

        $this->ledgers->storeSnapshot(self::id());

        self::assertSame($right, $this->snapshots->rows);
    }

    /** A repository may leave out events it no longer reads, and still say what the last version is. */
    #[Test]
    public function theVersionIsTheOneTheMessageRepositoryGives(): void
    {
        $this->post(Books::sale('sale:1'));
        $this->ledgers->storeSnapshot(self::id());
        $this->post(Books::sale('sale:2'));
        $this->post(Books::sale('sale:3'));
        $messages = new RewritingMessageRepository($this->messages, static fn(Message $message): array => (
            $message->aggregateVersion() === 5 ? [] : [$message]
        ));

        $ledger = self::repository($messages, $this->snapshots)->retrieve(self::id());

        self::assertSame(5, $ledger->aggregateRootVersion());
        self::assertEquals(self::repository($messages)->retrieve(self::id()), $ledger);
    }

    /** An upcaster can split one stored event into two with the same version. */
    #[Test]
    public function noPartOfTheEventASnapshotWasTakenAtIsAppliedAgain(): void
    {
        $this->post(Books::sale('sale:1'));
        $sale = Books::sale('sale:1');
        $this->post($sale->reversedAs(JournalSource::fromEvent('refund:1'), Instant::of(Books::AT + 1)));
        $messages = new RewritingMessageRepository($this->messages, static fn(Message $message): array => (
            $message->aggregateVersion() === 4
                ? [new Message(new AccountOpened(Books::cash()), $message->headers()), $message]
                : [$message]
        ));
        $ledgers = self::repository($messages, $this->snapshots);
        $ledgers->storeSnapshot(self::id());

        self::assertEquals(self::repository($messages)->retrieve(self::id()), $ledgers->retrieve(self::id()));
    }

    /** Replaying reports it as EventSauce does, so a snapshot must too. */
    #[Test]
    public function anUnreadableEventIsReportedAsInAReplay(): void
    {
        $this->post(Books::sale('sale:1'));
        $this->ledgers->storeSnapshot(self::id());
        $messages = new RewritingMessageRepository(
            $this->messages,
            static fn(): array => throw new RuntimeException('This event cannot be read.'),
        );

        $this->expectException(UnableToReconstituteAggregateRoot::class);
        $this->expectExceptionMessage('This event cannot be read.');

        self::repository($messages, $this->snapshots)->retrieve(self::id());
    }

    /** As after an older copy of the event store is restored, but not of the snapshots. */
    #[Test]
    public function aSnapshotAheadOfItsStreamIsNotUsed(): void
    {
        $this->post(Books::sale('sale:1'));
        $older = $this->messages;
        $this->messages = new InMemoryMessageRepository();
        $this->messages->persist(...$older->retrieveAll(self::id()));
        $this->ledgers = self::repository($this->messages, $this->snapshots);
        $sale = Books::sale('sale:2');
        $this->post($sale);
        $this->ledgers->storeSnapshot(self::id());

        $restored = self::repository($older, $this->snapshots)->retrieve(self::id());

        self::assertSame(3, $restored->aggregateRootVersion());
        self::assertTrue($restored->recordEntry($sale->source, $sale)->isOk(), 'sale:2 is not in the restored store.');
    }

    #[Test]
    public function aSnapshotOfAnotherLedgerIsNotUsed(): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());
        $snapshots = new class($this->snapshots) implements SnapshotRepository {
            public function __construct(
                private readonly JsonSnapshotRepository $snapshots,
            ) {}

            /** @param Snapshot<mixed> $snapshot */
            public function persist(Snapshot $snapshot): void {}

            /** @return Snapshot<mixed>|null */
            public function retrieve(AggregateRootId $id): ?Snapshot
            {
                return $this->snapshots->retrieve(LedgerId::fromString('books-1'));
            }
        };
        $other = LedgerId::fromString('books-2');
        $messages = new InMemoryMessageRepository();

        foreach ($this->messages->retrieveAll(self::id()) as $message) {
            $messages->persist($message->withHeader('__aggregate_root_id', $other));
        }

        self::assertEquals(
            self::repository($messages)->retrieve($other),
            self::repository($messages, $snapshots)->retrieve($other),
        );
    }

    #[Test]
    public function nothingIsStoredForAnEmptyLedger(): void
    {
        $this->ledgers->storeSnapshot(self::id());

        self::assertSame([], $this->snapshots->rows);

        self::assertSame(0, $this->ledgers->retrieve(self::id())->aggregateRootVersion());

        $this->post(Books::sale('sale:1'));

        self::assertEquals($this->replayed(), $this->ledgers->retrieve(self::id()));
    }

    /** The posting may never have been stored, and the snapshot would say for good that it was. */
    #[Test]
    public function aLedgerThatRecordedSomethingCannotBeSnapshotted(): void
    {
        $ledger = $this->ledgers->retrieve(self::id());
        $ledger->closePeriod(new AccountingPeriod('2025', Instant::of(Books::AT)));
        $ledger->releaseEvents();

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'This ledger object recorded something, and cannot tell whether it was saved. Load the ledger again '
            . 'before taking a snapshot.',
        );

        $ledger->createSnapshot();
    }

    #[Test]
    public function aRepositoryWithNowhereToKeepSnapshotsSaysSo(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('Pass a snapshot repository to EventSourcedLedgerRepository to store snapshots.');

        self::repository($this->messages)->storeSnapshot(self::id());
    }

    #[Test]
    public function anEventAfterTheSnapshotThatCannotBeAppliedIsReportedAsInAReplay(): void
    {
        $this->fillTheBooks();
        $this->ledgers->storeSnapshot(self::id());
        $corrupt = new AccountOpened(new AccountReference(AccountType::Equity, Books::cash()->code));
        $this->ledgers->persistEvents(self::id(), $this->replayed()->aggregateRootVersion() + 1, $corrupt);

        try {
            $this->ledgers->retrieve(self::id());
            self::fail('A corrupt stream was loaded.');
        } catch (UnableToReconstituteAggregateRoot $refusal) {
            self::assertStringContainsString('Ledger stream is corrupt: account cash', $refusal->getMessage());
            self::assertInstanceOf(InvariantViolationException::class, $refusal->getPrevious());
        }
    }

    /** EventSauce's own repository keeps the snapshot as an object, not as JSON. */
    #[Test]
    public function aSnapshotCanBeKeptAsAnObject(): void
    {
        $this->fillTheBooks();
        $ledgers = self::repository($this->messages, new InMemorySnapshotRepository());

        $ledgers->storeSnapshot(self::id());

        self::assertEquals($this->replayed(), $ledgers->retrieve(self::id()));
    }

    /** Books that hold one of everything a ledger remembers. The last event is at version 11. */
    private function fillTheBooks(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);
        $ledger = $this->ledgers->retrieve(self::id());
        $transfer = Books::transfer('txn-1');
        $ledger->recordTransaction($transfer, Books::posted($transfer))->expect('open');
        $ledger->reverse($sale, JournalSource::fromEvent('refund:1'), Instant::of(Books::AT + 1))->expect('open');
        $this->ledgers->persist($ledger);
        $numbered = JournalEntry::of(
            JournalSource::fromEvent('sale:2'),
            Instant::of(Books::AT),
            new Vector([
                JournalLine::debit(new AccountReference(AccountType::Asset, '1000'), Books::gbp('5.00')),
                JournalLine::credit(new AccountReference(AccountType::Income, '4000'), Books::gbp('5.00')),
            ]),
            JournalSource::fromEvent('sale:0'),
        );
        $this->post($numbered);
        $ledger = $this->ledgers->retrieve(self::id());
        $ledger->closePeriod(new AccountingPeriod('2025', Instant::of(Books::AT + 100, 5)));
        $this->ledgers->persist($ledger);
    }

    /**
     * @return Generator<int, object, void, 0|positive-int>
     */
    private static function noEvents(): Generator
    {
        yield from [];

        return 1;
    }

    private function post(JournalEntry $entry): void
    {
        $ledger = $this->ledgers->retrieve(self::id());
        $ledger->recordEntry($entry->source, $entry)->expect('open');
        $this->ledgers->persist($ledger);
    }

    private function replayed(): Ledger
    {
        return self::repository($this->messages)->retrieve(self::id());
    }

    private static function repository(
        MessageRepository $messages,
        ?SnapshotRepository $snapshots = null,
        ?TransactionTypeRegistry $types = null,
    ): EventSourcedLedgerRepository {
        return new EventSourcedLedgerRepository(
            $messages,
            LedgerClassNames::inflector('acme'),
            types: $types,
            snapshots: $snapshots,
        );
    }

    private static function id(): LedgerId
    {
        return LedgerId::fromString('books-1');
    }
}
