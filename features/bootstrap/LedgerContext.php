<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\TableNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\DateTime\LocalDate;
use Brick\DateTime\LocalDateTime;
use Brick\DateTime\TimeZone;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSide;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Transfer;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;
use Superscript\Monads\Result\Result;

/**
 * Acceptance steps for the ledger. Every command runs against a ledger loaded
 * from a real EventSauce repository and is persisted back to it, and every
 * assertion reads the persisted message stream, never objects the steps built
 * locally.
 */
final class LedgerContext implements Context
{
    /** When the examples happen unless a step names a date: 15 June 2025, 15:15 UTC. */
    private const string DEFAULT_TIME = '2025-06-15T15:15';

    private ?InMemoryMessageRepository $messages = null;

    /** @var EventSourcedAggregateRootRepository<Ledger>|null */
    private ?EventSourcedAggregateRootRepository $repository = null;

    private ?LedgerId $ledgerId = null;

    /** The last entry the ledger accepted, for `that entry is reversed`. */
    private ?JournalEntry $lastEntry = null;

    private ?string $refusal = null;

    private ?string $closeRefusal = null;

    #[Given('an empty ledger')]
    public function anEmptyLedger(): void
    {
        Books::register();

        $this->messages = new InMemoryMessageRepository();
        $this->repository = new EventSourcedAggregateRootRepository(Ledger::class, $this->messages);
        $this->ledgerId = LedgerId::fromString('books-1');
    }

    #[When('an entry :reference is posted with these lines:')]
    public function anEntryIsPostedWithTheseLines(string $reference, TableNode $table): void
    {
        $lines = [];

        foreach ($table->getColumnsHash() as $row) {
            $account = new AccountReference(AccountType::from($row['type']), self::nonEmpty($row['account']));
            $amount = Money::of($row['amount'], $row['currency']);
            $lines[] = JournalSide::from($row['side']) === JournalSide::Debit
                ? JournalLine::debit($account, $amount)
                : JournalLine::credit($account, $amount);
        }

        try {
            $entry = JournalEntry::of(
                JournalSource::fromEvent(self::nonEmpty($reference)),
                self::at(self::DEFAULT_TIME),
                new Vector($lines),
            );
        } catch (InvariantViolationException|LogicException $refusal) {
            $this->refusal = $refusal->getMessage();

            return;
        }

        $this->post($entry);
    }

    #[When('a sale :reference is posted for :amount GBP')]
    public function aSaleIsPosted(string $reference, string $amount): void
    {
        $this->post($this->sale($reference, $amount, self::at(self::DEFAULT_TIME)));
    }

    #[When('a sale :reference is posted for :amount GBP on :date')]
    public function aSaleIsPostedOn(string $reference, string $amount, string $date): void
    {
        $this->post($this->sale($reference, $amount, self::startOf($date)));
    }

    #[When('a transfer :id of :amount GBP is recorded')]
    public function aTransferIsRecorded(string $id, string $amount): void
    {
        $transaction = new PostedTransaction(
            TransactionId::fromString(self::nonEmpty($id)),
            new Transfer(),
            Money::of($amount, 'GBP'),
            new Provenance('invoice', "inv_{$id}"),
            self::at(self::DEFAULT_TIME),
        );
        $entry = Books::posted($transaction);

        $this->command(static fn(Ledger $ledger): Result => $ledger->recordTransaction($transaction, $entry), $entry);
    }

    #[When('that entry is reversed')]
    public function thatEntryIsReversed(): void
    {
        $original = $this->lastEntry ?? throw new RuntimeException('No entry has been posted to reverse.');

        $this->reverse($original, "{$original->source->reference}:reversed");
    }

    #[When('sale :sale for :amount GBP is reversed as :reference')]
    public function aSaleIsReversedAs(string $sale, string $amount, string $reference): void
    {
        $this->reverse($this->sale($sale, $amount, self::at(self::DEFAULT_TIME)), $reference);
    }

    #[When('the books for :label are closed at the start of :date')]
    public function theBooksAreClosed(string $label, string $date): void
    {
        $ledger = $this->ledger();

        try {
            $ledger->closePeriod(new AccountingPeriod(self::nonEmpty($label), self::startOf($date)));
        } catch (InvariantViolationException|LogicException $refusal) {
            $this->closeRefusal = $refusal->getMessage();

            return;
        }

        $this->repository()->persist($ledger);
    }

    #[Then('the entry debits :account with :amount :currency')]
    public function theEntryDebits(string $account, string $amount, string $currency): void
    {
        $this->assertLine(JournalSide::Debit, $account, Money::of($amount, $currency));
    }

    #[Then('the entry credits :account with :amount :currency')]
    public function theEntryCredits(string $account, string $amount, string $currency): void
    {
        $this->assertLine(JournalSide::Credit, $account, Money::of($amount, $currency));
    }

    #[Then('the entry has exactly :count lines')]
    public function theEntryHasExactlyLines(int $count): void
    {
        $lines = $this->postedEntry()->lines->count();

        if ($lines !== $count) {
            throw new RuntimeException("Expected {$count} lines, the entry has {$lines}.");
        }
    }

    #[Then('the entry points back to transaction :id')]
    public function theEntryPointsBackToTransaction(string $id): void
    {
        $source = $this->postedEntry()->source;

        if (!$source->equals(JournalSource::fromTransaction(TransactionId::fromString(self::nonEmpty($id))))) {
            throw new RuntimeException("The entry was posted for {$source->type->value} {$source->reference}.");
        }
    }

    #[Then('the entry names :reference as the entry it reverses')]
    public function theEntryNamesTheEntryItReverses(string $reference): void
    {
        $reverses = $this->postedEntry()->reverses;

        if ($reverses === null || !$reverses->equals(JournalSource::fromEvent(self::nonEmpty($reference)))) {
            throw new RuntimeException('The entry reverses ' . ($reverses->reference ?? 'nothing') . '.');
        }
    }

    #[Then('the ledger refuses the entry with :message')]
    public function theLedgerRefusesTheEntryWith(string $message): void
    {
        if ($this->refusal !== $message) {
            throw new RuntimeException(
                'Expected the refusal "' . $message . '", got "' . ($this->refusal ?? 'none') . '".',
            );
        }
    }

    #[Then('the ledger refuses to close the books with :message')]
    public function theLedgerRefusesToCloseTheBooksWith(string $message): void
    {
        if ($this->closeRefusal !== $message) {
            throw new RuntimeException(
                'Expected the refusal "' . $message . '", got "' . ($this->closeRefusal ?? 'none') . '".',
            );
        }
    }

    #[Then('the ledger now holds :recorded transaction and :posted journal entry')]
    #[Then('the ledger now holds :recorded transactions and :posted journal entries')]
    #[Then('the ledger now holds :recorded transactions and :posted journal entry')]
    #[Then('the ledger now holds :recorded transaction and :posted journal entries')]
    public function theLedgerNowHolds(int $recorded, int $posted): void
    {
        $transactions = 0;
        $entries = 0;

        foreach ($this->stored() as $event) {
            $transactions += $event instanceof TransactionRecorded ? 1 : 0;
            $entries += $event instanceof JournalEntryPosted ? 1 : 0;
        }

        if ($transactions !== $recorded || $entries !== $posted) {
            throw new RuntimeException(
                "Expected {$recorded} transactions and {$posted} entries, the stream holds {$transactions} and {$entries}.",
            );
        }
    }

    private function reverse(JournalEntry $original, string $reference): void
    {
        $source = JournalSource::fromEvent(self::nonEmpty($reference));

        $this->command(
            static fn(Ledger $ledger): Result => $ledger->reverse($original, $source, $original->occurredAt),
            $original->reversedAs($source, $original->occurredAt),
        );
    }

    private function post(JournalEntry $entry): void
    {
        $this->command(static fn(Ledger $ledger): Result => $ledger->recordEntry($entry->source, $entry), $entry);
    }

    /**
     * @param Closure(Ledger): Result<JournalSource, ClosedAccountingPeriod> $command
     */
    private function command(Closure $command, JournalEntry $entry): void
    {
        $ledger = $this->ledger();

        try {
            $result = $command($ledger);
        } catch (InvariantViolationException|LogicException $refusal) {
            $this->refusal = $refusal->getMessage();

            return;
        }

        if ($result->isErr()) {
            $this->refusal = $result->unwrapErr()->message();

            return;
        }

        $this->repository()->persist($ledger);
        $this->lastEntry = $entry;
    }

    private function sale(string $reference, string $amount, Instant $at): JournalEntry
    {
        return JournalEntry::of(JournalSource::fromEvent(self::nonEmpty($reference)), $at, new Vector([
            JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of($amount, 'GBP')),
            JournalLine::credit(new AccountReference(AccountType::Income, 'sales'), Money::of($amount, 'GBP')),
        ]));
    }

    private function assertLine(JournalSide $side, string $account, Money $amount): void
    {
        foreach ($this->postedEntry()->lines as $line) {
            if ($line->side === $side && $line->account->code === $account && $line->amount->isEqualTo($amount)) {
                return;
            }
        }

        throw new RuntimeException("The entry has no {$side->value} of {$amount} to {$account}.");
    }

    /**
     * The last entry in the persisted stream.
     */
    private function postedEntry(): JournalEntry
    {
        $entry = null;

        foreach ($this->stored() as $event) {
            if (!$event instanceof JournalEntryPosted) {
                continue;
            }

            $entry = $event->entry;
        }

        return $entry ?? throw new RuntimeException('The stream holds no journal entry.');
    }

    /**
     * @return list<object>
     */
    private function stored(): array
    {
        $messages = $this->messages ?? throw new RuntimeException('The scenario has no ledger.');
        $events = [];

        foreach ($messages->retrieveAll($this->ledgerId()) as $message) {
            $events[] = $message->payload();
        }

        return $events;
    }

    private function ledger(): Ledger
    {
        return $this->repository()->retrieve($this->ledgerId());
    }

    /**
     * @return EventSourcedAggregateRootRepository<Ledger>
     */
    private function repository(): EventSourcedAggregateRootRepository
    {
        return $this->repository ?? throw new RuntimeException('The scenario has no ledger.');
    }

    private function ledgerId(): LedgerId
    {
        return $this->ledgerId ?? throw new RuntimeException('The scenario has no ledger.');
    }

    private static function at(string $localDateTime): Instant
    {
        return LocalDateTime::parse($localDateTime)->atTimeZone(TimeZone::utc())->getInstant();
    }

    private static function startOf(string $date): Instant
    {
        return LocalDate::parse($date)
            ->atTime(\Brick\DateTime\LocalTime::midnight())
            ->atTimeZone(TimeZone::utc())
            ->getInstant();
    }

    /**
     * @return non-empty-string
     */
    private static function nonEmpty(string $value): string
    {
        return $value !== '' ? $value : throw new RuntimeException('A step value cannot be empty.');
    }
}
