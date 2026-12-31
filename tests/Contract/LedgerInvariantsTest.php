<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use Closure;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\LedgerNotReloaded;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Contracts\SourcePostedDifferently;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\JsonRoundTripMessageRepository;
use JoelButcher\Ledger\Tests\Contract\Fixtures\JsonSnapshotRepository;
use JoelButcher\Ledger\Tests\Contract\Fixtures\RandomBooks;
use JoelButcher\Ledger\Tests\Contract\Fixtures\VersionCheckingMessageRepository;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;
use Psl\Math;
use Psl\Vec;

/**
 * The two promises the ledger makes about any history, checked over random ones:
 * every currency sums to zero, and a ledger loaded from its store behaves as the
 * one that wrote it.
 *
 * Each seed plays the same mix of commands in a random order. Every command goes
 * to a ledger that has been in memory from the start, and to one just loaded from
 * the JSON store. Both must answer as the test's own record of the books says, and
 * must record the same events. To replay a failure, run the seed it names.
 *
 * It covers nothing on purpose: a line that only random postings reach has no test
 * that explains it, so it must still fail the coverage gate.
 */
#[CoversNothing]
final class LedgerInvariantsTest extends TestCase
{
    private const int SEEDS = 40;

    private RandomBooks $books;

    private JsonRoundTripMessageRepository $messages;

    private EventSourcedLedgerRepository $ledgers;

    /** The same stream, loaded through snapshots. */
    private EventSourcedLedgerRepository $snapshotted;

    private int $sent = 0;

    /** The ledger that is never reloaded. */
    private Ledger $live;

    /** Names the seed and the step in every failure message. */
    private string $context = '';

    /** The last close, in seconds, or null while every period is open. */
    private ?int $closedThrough = null;

    /** @var list<JournalEntry> every accepted event-backed entry */
    private array $entries = [];

    /** @var list<array{PostedTransaction, JournalEntry}> every accepted transaction */
    private array $transactions = [];

    /** @var list<array{class-string, array<array-key, mixed>}> every event the live ledger recorded */
    private array $recorded = [];

    /** @var array<string, array<string, int>> what {@see add()} makes of every accepted posting */
    private array $balances = [];

    protected function setUp(): void
    {
        Books::register();

        $this->messages = new JsonRoundTripMessageRepository(new VersionCheckingMessageRepository());
        $this->ledgers = new EventSourcedLedgerRepository($this->messages, LedgerClassNames::inflector('acme'));
        $this->snapshotted = new EventSourcedLedgerRepository(
            $this->messages,
            LedgerClassNames::inflector('acme'),
            snapshots: new JsonSnapshotRepository(),
        );
        $this->live = Ledger::open(self::id());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function seeds(): iterable
    {
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            yield "seed {$seed}" => [$seed];
        }
    }

    #[Test]
    #[DataProvider('seeds')]
    public function everyCurrencySumsToZeroAndAReloadedLedgerBehavesAsTheLiveOne(int $seed): void
    {
        $this->books = new RandomBooks($seed);

        // The first and last commands are fixed, so every seed has something to repeat, and a late posting.
        $commands = [
            'entry',
            'transaction',
            ...$this->books->shuffle([
                ...Vec\fill(7, 'transaction'),
                ...Vec\fill(7, 'entry'),
                ...Vec\fill(4, 'reversal'),
                ...Vec\fill(2, 'close'),
                ...Vec\fill(2, 'repeated transaction'),
                ...Vec\fill(2, 'repeated entry'),
                ...Vec\fill(2, 'repeated source with other money'),
                ...Vec\fill(2, 'reclassified account'),
            ]),
            'close',
            'repeated close',
            'late entry',
            'repeated transaction',
        ];

        foreach ($commands as $step => $command) {
            $this->context = "Seed {$seed}, step {$step} ({$command}):";
            $this->play($command, "step-{$step}");
            $this->assertTheStoredBooksBalance();
        }

        self::assertSame(
            $this->recorded,
            self::written(Vec\map($this->stored(), static fn(Message $message): object => $message->payload())),
            "Seed {$seed}: the store must hold what the live ledger recorded.",
        );
    }

    /**
     * @param non-empty-string $reference a source nothing has used
     */
    private function play(string $command, string $reference): void
    {
        match ($command) {
            'transaction' => $this->postTransaction($reference),
            'entry' => $this->postEntry($this->books->entry($reference, $this->anyTime())),
            'reversal' => $this->reverse($reference),
            'late entry' => $this->postEntry($this->books->entry(
                $reference,
                Instant::of(($this->closedThrough ?? Books::AT) - 1),
            )),
            'close' => $this->close($reference),
            'repeated close' => $this->closeAgain($reference),
            'repeated transaction' => $this->repeatTransaction(),
            'repeated entry' => $this->repeatEntry(
                static fn(JournalEntry $entry): JournalEntry => $entry,
                SourceAlreadyPosted::class,
            ),
            'repeated source with other money' => $this->repeatEntry(
                $this->books->withMoreMoney(...),
                SourcePostedDifferently::class,
            ),
            'reclassified account' => $this->reclassify($reference),
            default => throw new LogicException("No such command: {$command}."),
        };
    }

    /**
     * @param non-empty-string $id
     */
    private function postTransaction(string $id): void
    {
        $transaction = $this->books->transaction($id, $this->anyTime());
        $entry = $this->books->entryFor($transaction);

        if ($this->post($entry, self::recordingTransaction($transaction, $entry))) {
            $this->transactions[] = [$transaction, $entry];
        }
    }

    private function postEntry(JournalEntry $entry): void
    {
        if ($this->post($entry, self::recordingEntry($entry))) {
            $this->entries[] = $entry;
        }
    }

    /**
     * @param non-empty-string $reference
     */
    private function reverse(string $reference): void
    {
        $posting = $this->anyPosting();
        $reversal = $posting->reversedAs(JournalSource::fromEvent($reference), $this->anyTime());

        foreach (self::add(self::add([], $posting), $reversal) as $accounts) {
            self::assertSame([], Vec\filter($accounts), "{$this->context} a reversal must leave every account at nil.");
        }

        $this->postEntry($reversal);
    }

    /**
     * Posts under a source nothing has used, so only a closed period may refuse it.
     *
     * @param Closure(Ledger): string $command
     */
    private function post(JournalEntry $entry, Closure $command): bool
    {
        $source = "{$entry->source->type->value}:{$entry->source->reference}";

        if ($this->closedThrough !== null && $entry->occurredAt->getEpochSecond() < $this->closedThrough) {
            $this->refuse($command, 'closed period: The ledger is closed through ');

            return false;
        }

        $this->send($command, "posted {$source}", "posted {$source}");

        $this->balances = self::add($this->balances, $entry);

        return true;
    }

    /**
     * @param non-empty-string $label
     */
    private function close(string $label): void
    {
        $closesAt = ($this->closedThrough ?? Books::AT) + $this->books->between(1, 10_000);
        $period = new AccountingPeriod($label, Instant::of($closesAt));

        $this->send(self::closing($period), 'closed', 'closed');
        $this->closedThrough = $closesAt;
    }

    /**
     * @param non-empty-string $label
     */
    private function closeAgain(string $label): void
    {
        $period = new AccountingPeriod($label, Instant::of($this->closedThrough ?? Books::AT));

        $this->refuse(
            self::closing($period),
            InvariantViolationException::class . ': The ledger is already closed through ',
        );
    }

    private function repeatTransaction(): void
    {
        [$transaction, $entry] = $this->books->pick($this->transactions);

        $this->send(
            self::recordingTransaction($transaction, $entry),
            LedgerNotReloaded::class,
            SourceAlreadyPosted::class,
        );
    }

    /**
     * @param Closure(JournalEntry): JournalEntry $change
     * @param class-string<LogicException> $refusal what the reloaded ledger answers
     */
    private function repeatEntry(Closure $change, string $refusal): void
    {
        $entry = $change($this->books->pick($this->entries));

        // The live ledger can't know whether its own posting was saved, so it says that instead.
        $this->send(self::recordingEntry($entry), LedgerNotReloaded::class, $refusal);
    }

    /**
     * @param non-empty-string $reference
     */
    private function reclassify(string $reference): void
    {
        $posting = $this->anyPosting();
        $openTime = Instant::of($this->closedThrough ?? Books::AT);

        $this->refuse(
            self::recordingEntry($this->books->reclassifying($posting, $reference, $openTime)),
            InvariantViolationException::class
            . ": Account {$posting->lines->at(0)->account->code} is already open as ",
        );
    }

    /**
     * Sends a command both ledgers must refuse alike, word for word.
     *
     * @param Closure(Ledger): string $command
     * @param non-empty-string $refusal how both answers start
     */
    private function refuse(Closure $command, string $refusal): void
    {
        $this->send($command, $refusal, $refusal);

        self::assertSame(
            self::answer($this->live, $command),
            self::answer($this->ledgers->retrieve(self::id()), $command),
            "{$this->context} the ledgers must refuse in the same words.",
        );
    }

    /**
     * Sends the command to the live ledger and to a reloaded one, and stores what the live one recorded.
     *
     * @param Closure(Ledger): string $command
     * @param non-empty-string $live how the live ledger's answer starts
     * @param non-empty-string $reloaded how the reloaded ledger's answer starts
     */
    private function send(Closure $command, string $live, string $reloaded): void
    {
        $other = $this->ledgers->retrieve(self::id());

        self::assertStringStartsWith($live, self::answer($this->live, $command), "{$this->context} the live ledger.");
        self::assertStringStartsWith($reloaded, self::answer($other, $command), "{$this->context} the reloaded one.");

        $events = Vec\values($this->live->releaseEvents());
        $written = self::written($events);

        self::assertSame($written, self::written(Vec\values($other->releaseEvents())), "{$this->context} the events.");
        self::assertSame(
            $this->live->aggregateRootVersion(),
            $other->aggregateRootVersion(),
            "{$this->context} the versions.",
        );

        $this->recorded = [...$this->recorded, ...$written];
        $this->ledgers->persistEvents(self::id(), $this->live->aggregateRootVersion(), ...$events);

        // Every third time, so most loads have both a snapshot and events after it.
        if ((++$this->sent % 3) === 0) {
            $this->snapshotted->storeSnapshot(self::id());
        }

        self::assertEquals(
            $this->ledgers->retrieve(self::id()),
            $this->snapshotted->retrieve(self::id()),
            "{$this->context} a ledger from a snapshot must be the same as a replayed one.",
        );
    }

    /**
     * Reads the lines back from the store, so the sums are of what was kept and not of what was sent.
     */
    private function assertTheStoredBooksBalance(): void
    {
        $balances = [];

        foreach ($this->stored() as $message) {
            $event = $message->payload();

            if (!$event instanceof JournalEntryPosted) {
                continue;
            }

            $balances = self::add($balances, $event->entry);
        }

        self::assertNotSame([], $balances, "{$this->context} nothing was summed.");

        foreach ($balances as $currency => $accounts) {
            self::assertSame(0, Math\sum(Vec\values($accounts)), "{$this->context} {$currency} must sum to zero.");
        }

        self::assertSame($this->balances, $balances, "{$this->context} the account balances.");
    }

    /**
     * @param Closure(Ledger): string $command
     *
     * @return string what the ledger answered, or the refusal's class and message
     */
    private static function answer(Ledger $ledger, Closure $command): string
    {
        try {
            return $command($ledger);
        } catch (InvariantViolationException|LogicException $refusal) {
            return $refusal::class . ": {$refusal->getMessage()}";
        }
    }

    /**
     * @param array<string, array<string, int>> $balances currency => account code => debits less credits, in minor units
     *
     * @return array<string, array<string, int>> the balances once the entry is posted
     */
    private static function add(array $balances, JournalEntry $entry): array
    {
        foreach ($entry->lines as $line) {
            $currency = $line->amount->getCurrency()->getCurrencyCode();
            $code = $line->account->code;
            $minor = $line->amount->getMinorAmount()->toInt();
            $balances[$currency][$code] = ($balances[$currency][$code] ?? 0) + ($line->isDebit() ? $minor : -$minor);
        }

        return $balances;
    }

    /**
     * @return Closure(Ledger): string
     */
    private static function recordingTransaction(PostedTransaction $transaction, JournalEntry $entry): Closure
    {
        return static function (Ledger $ledger) use ($transaction, $entry): string {
            $result = $ledger->recordTransaction($transaction, $entry);

            return $result->isErr()
                ? "closed period: {$result->unwrapErr()->message()}"
                : "posted {$result->unwrap()->type->value}:{$result->unwrap()->reference}";
        };
    }

    /**
     * @return Closure(Ledger): string
     */
    private static function recordingEntry(JournalEntry $entry): Closure
    {
        return static function (Ledger $ledger) use ($entry): string {
            $result = $ledger->recordEntry($entry->source, $entry);

            return $result->isErr()
                ? "closed period: {$result->unwrapErr()->message()}"
                : "posted {$result->unwrap()->type->value}:{$result->unwrap()->reference}";
        };
    }

    /**
     * @return Closure(Ledger): string
     */
    private static function closing(AccountingPeriod $period): Closure
    {
        return static function (Ledger $ledger) use ($period): string {
            $ledger->closePeriod($period);

            return 'closed';
        };
    }

    /** Within a day of the first posting, so some postings fall in a closed period and most do not. */
    private function anyTime(): Instant
    {
        return Instant::of(Books::AT + $this->books->between(0, 86_400));
    }

    private function anyPosting(): JournalEntry
    {
        return $this->books->pick([
            ...$this->entries,
            ...Vec\map($this->transactions, static fn(array $posting): JournalEntry => $posting[1]),
        ]);
    }

    /**
     * @return list<Message>
     */
    private function stored(): array
    {
        return Vec\values($this->messages->retrieveAll(self::id()));
    }

    /**
     * @param list<object> $events
     *
     * @return list<array{class-string, array<array-key, mixed>}> each event as the store would write it
     */
    private static function written(array $events): array
    {
        return Vec\map($events, static fn(object $event): array => [
            $event::class,
            $event instanceof SerializablePayload ? $event->toPayload() : [],
        ]);
    }

    private static function id(): LedgerId
    {
        return LedgerId::fromString('books-1');
    }
}
