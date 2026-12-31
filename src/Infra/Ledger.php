<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Infra;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Snapshotting\AggregateRootWithSnapshotting;
use EventSauce\EventSourcing\Snapshotting\SnapshottingBehaviour;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerAggregateRoot;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\UnreadableLedgerSnapshot;
use JoelButcher\Ledger\Core\Corrections;
use JoelButcher\Ledger\Core\EntryFingerprint;
use JoelButcher\Ledger\Core\Events\AccountingPeriodClosed;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Core\LedgerEventNames;
use JoelButcher\Ledger\Core\LedgerPolicy;
use JoelButcher\Ledger\Core\LedgerPostingRules;
use JoelButcher\Ledger\Core\LedgerSnapshotState;
use JoelButcher\Ledger\Core\SourceKey;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use LogicException;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * The EventSauce aggregate root behind {@see LedgerAggregateRoot}.
 *
 * Every posting is checked by {@see LedgerPolicy} before anything is recorded,
 * and a source already posted is refused, so a journal entry is written once.
 * Posting into a closed accounting period is an expected outcome rather than a
 * programmer error, so it comes back as an `Err` with nothing recorded.
 */
final class Ledger implements LedgerAggregateRoot, AggregateRootWithSnapshotting
{
    /** @use AggregateRootBehaviour<LedgerId> */
    use AggregateRootBehaviour;
    use SnapshottingBehaviour;

    /** @var array<string, string> source key => {@see EntryFingerprint} of what it posted */
    private array $postedSources = [];

    /**
     * The sources this object recorded itself. It cannot know whether they were
     * saved, so they are kept apart from the ones it was loaded with.
     *
     * @var array<string, true> source key => recorded here
     */
    private array $sourcesRecordedHere = [];

    /** Null until a posting corrects another. */
    private ?Corrections $corrections = null;

    /** Whether this object recorded anything, so that it may hold more than the store does. */
    private bool $recordedHere = false;

    /** @var array<string, AccountType> account code => classification */
    private array $openedAccounts = [];

    /** Exclusive: nothing dated before this may be posted. Null while no period has been closed. */
    private ?Instant $closedThrough = null;

    /** Null for the global registry, which is looked up at each posting because it can still grow. */
    private ?TransactionTypeRegistry $types = null;

    /**
     * @param ?TransactionTypeRegistry $types the registry to check transactions against, or null for the global one
     */
    public static function open(LedgerId $id, ?TransactionTypeRegistry $types = null): self
    {
        return new self($id)->usingTypes($types);
    }

    /**
     * EventSauce builds the ledger from its events alone, so the repository gives it the
     * registry afterwards.
     *
     * @internal pass `types` to {@see EventSourcedLedgerRepository} or {@see open()}
     */
    public function usingTypes(?TransactionTypeRegistry $types): self
    {
        $this->types = $types;

        return $this;
    }

    /**
     * Whether this ledger checks transactions against the same registry as the repository
     * that is about to save it.
     *
     * @internal
     */
    public function checksAgainst(?TransactionTypeRegistry $types): bool
    {
        $global = TransactionTypeRegistry::global();

        return ($this->types ?? $global) === ($types ?? $global);
    }

    #[\NoDiscard('an Err means nothing was recorded')]
    public function recordTransaction(Transaction $transaction, JournalEntry $entry): Result
    {
        $key = SourceKey::of($entry->source);
        $fact = LedgerPolicy::assertCanRecordTransaction(
            $transaction,
            $entry,
            $this->postedSources[$key] ?? null,
            $this->sourcesRecordedHere[$key] ?? false,
            $this->types ?? TransactionTypeRegistry::global(),
        );

        $accounts = LedgerPolicy::accountsToOpen($entry, $this->openedAccounts);
        $refusal = LedgerPostingRules::periodRefusal($entry->occurredAt, $this->closedThrough);

        if ($refusal !== null) {
            return Err($refusal);
        }

        $this->openAccounts($accounts);

        $this->record(new TransactionRecorded($fact));
        $this->record(new JournalEntryPosted($entry));
        $this->sourcesRecordedHere[$key] = true;

        return Ok($entry->source);
    }

    #[\NoDiscard('an Err means nothing was recorded')]
    public function recordEntry(JournalSource $source, JournalEntry $entry): Result
    {
        $key = SourceKey::of($source);
        LedgerPolicy::assertCanRecordEntry(
            $source,
            $entry,
            $this->postedSources[$key] ?? null,
            $this->sourcesRecordedHere[$key] ?? false,
        );

        return $this->postEntry($entry);
    }

    #[\NoDiscard('an Err means nothing was recorded')]
    public function reverse(JournalEntry $original, JournalSource $source, Instant $occurredAt): Result
    {
        $reversal = $original->reversedAs($source, $occurredAt);
        $key = SourceKey::of($source);
        LedgerPolicy::assertCanRecordEntry(
            $source,
            $reversal,
            $this->postedSources[$key] ?? null,
            $this->sourcesRecordedHere[$key] ?? false,
        );

        LedgerPolicy::assertCanReverse(
            $original,
            $this->postedSources[SourceKey::of($original->source)] ?? null,
            $this->corrections ?? new Corrections(),
            $this->sourcesRecordedHere,
        );

        return $this->postEntry($reversal);
    }

    public function closePeriod(AccountingPeriod $period): void
    {
        LedgerPolicy::assertCanClosePeriod($period, $this->closedThrough);

        $this->record(new AccountingPeriodClosed($period));
    }

    /**
     * Posts an event-backed entry that the policy has allowed, unless its period is closed.
     *
     * @return Result<JournalSource, ClosedAccountingPeriod>
     */
    private function postEntry(JournalEntry $entry): Result
    {
        $accounts = LedgerPolicy::accountsToOpen($entry, $this->openedAccounts);
        $refusal = LedgerPostingRules::periodRefusal($entry->occurredAt, $this->closedThrough);

        if ($refusal !== null) {
            return Err($refusal);
        }

        $this->openAccounts($accounts);

        $this->record(new JournalEntryPosted($entry));
        $this->sourcesRecordedHere[SourceKey::of($entry->source)] = true;

        return Ok($entry->source);
    }

    /**
     * {@see LedgerPolicy::accountsToOpen()} has validated every line before this
     * records anything, so an entry that would reclassify an account refuses with an
     * empty buffer.
     *
     * @param list<AccountReference> $accounts
     */
    private function openAccounts(array $accounts): void
    {
        foreach ($accounts as $account) {
            $this->record(new AccountOpened($account));
        }
    }

    /**
     * Every event goes through here, never straight to `recordThat()`. An event that
     * {@see LedgerEventNames::EVENTS} lacks has no stored name, so it could be recorded
     * but not saved; the parameter's type makes PHPStan refuse it.
     *
     * @param new<value-of<LedgerEventNames::EVENTS>> $event
     */
    private function record(object $event): void
    {
        $this->recordThat($event);
        $this->recordedHere = true;
    }

    /**
     * What a snapshot stores. A ledger that recorded something is refused, saved or not:
     * it can't tell the difference, and a snapshot of a posting that was never stored
     * would report it as posted for good.
     *
     * @return array<string, mixed>
     */
    protected function createSnapshotState(): array
    {
        if ($this->recordedHere) {
            throw new LogicException(
                'This ledger object recorded something, and cannot tell whether it was saved. Load the ledger again '
                . 'before taking a snapshot.',
            );
        }

        return new LedgerSnapshotState(
            $this->postedSources,
            $this->openedAccounts,
            $this->closedThrough,
            $this->corrections ?? new Corrections(),
        )->toArray();
    }

    /**
     * @param LedgerId $id
     *
     * @throws UnreadableLedgerSnapshot when another version of this package stored it, or it is damaged
     */
    protected static function reconstituteFromSnapshotState(AggregateRootId $id, mixed $state): self
    {
        $snapshot = LedgerSnapshotState::fromArray($state);
        $ledger = new self($id);
        $ledger->postedSources = $snapshot->postedSources;
        $ledger->openedAccounts = $snapshot->openedAccounts;
        $ledger->closedThrough = $snapshot->closedThrough;
        $ledger->corrections = $snapshot->corrections->isEmpty() ? null : $snapshot->corrections;

        return $ledger;
    }

    protected function applyAccountOpened(AccountOpened $event): void
    {
        $code = $event->account->code;
        $existing = $this->openedAccounts[$code] ?? null;

        if ($existing !== null && $existing !== $event->account->type) {
            throw new LogicException("Ledger stream is corrupt: account {$code} was opened with conflicting types.");
        }

        $this->openedAccounts[$code] = $event->account->type;
    }

    protected function applyAccountingPeriodClosed(AccountingPeriodClosed $event): void
    {
        $this->closedThrough = $event->period->closesAt;
    }

    protected function applyTransactionRecorded(TransactionRecorded $event): void
    {
        // The fact is retained in the stream; dedup state is derived from the
        // posted entry (see applyJournalEntryPosted).
    }

    protected function applyJournalEntryPosted(JournalEntryPosted $event): void
    {
        $this->postedSources[SourceKey::of($event->entry->source)] = EntryFingerprint::of($event->entry);

        $original = $event->entry->reverses;

        if ($original === null) {
            return;
        }

        $this->corrections ??= new Corrections();
        $this->corrections->add($original, $this->postedSources[SourceKey::of($original)] ?? null, $event->entry);
    }
}
