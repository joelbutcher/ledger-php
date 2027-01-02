<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\AggregateRoot;
use Superscript\Monads\Result\Result;

/**
 * The domain-facing aggregate-root contract for the Ledger, narrowed to
 * {@see LedgerId}. The concrete EventSauce implementation lives in
 * `Infra\Ledger`.
 *
 * The ledger **guards**, it does not choose policy: which accounts a fact posts
 * to is decided by your code before the ledger is invoked, so
 * {@see recordTransaction()} receives an already-computed {@see JournalEntry}
 * and asserts it belongs to the transaction.
 *
 * Type-hint it; don't implement it. The refusals below are made by that one
 * implementation, so another would post without them, and a new command added here
 * would break it. To test code that posts, use a real ledger: it needs no store.
 *
 * @extends AggregateRoot<LedgerId>
 */
interface LedgerAggregateRoot extends AggregateRoot
{
    /**
     * Record a confirmed transaction fact and its balanced journal entry,
     * opening any not-yet-seen accounts first.
     *
     * Throws `Psl\Exception\InvariantViolationException` when the entry does not post
     * exactly this transaction (its source, timestamp, currency and per-side amount) or
     * moves an amount that would not read back from storage, and {@see UnsupportedTransactionType} when its
     * type is not registered or its codec refuses it. These are broken wiring, not
     * outcomes to handle.
     *
     * @throws SourceAlreadyPosted when the transaction is already recorded, as it is when a message is redelivered
     * @throws SourcePostedDifferently when its source already posted different money
     * @throws LedgerNotReloaded when this same object recorded the source, so it may not be saved
     *
     * @return Result<JournalSource, ClosedAccountingPeriod> `Ok` with the source the
     *         posting is recorded under — the ledger's dedup key for it, returned
     *         rather than re-derived. `Err` when the entry is dated behind a closed
     *         period, which is expected and which the caller must handle by re-dating
     *         into an open one; see {@see ClosedAccountingPeriod}.
     */
    #[\NoDiscard('an Err means nothing was recorded')]
    public function recordTransaction(Transaction $transaction, JournalEntry $entry): Result;

    /**
     * Record a balanced entry backed by a domain event rather than a transaction
     * fact, such as a sale being agreed. The entry must carry `$source`, and a
     * transaction source is refused: those go through {@see recordTransaction()}.
     *
     * @throws SourceAlreadyPosted when the entry is already posted for `$source`
     * @throws SourcePostedDifferently when `$source` already posted different money
     * @throws LedgerNotReloaded when this same object recorded `$source`, so it may not be saved
     *
     * @return Result<JournalSource, ClosedAccountingPeriod>
     */
    #[\NoDiscard('an Err means nothing was recorded')]
    public function recordEntry(JournalSource $source, JournalEntry $entry): Result;

    /**
     * Undo an entry in full: post its lines the other way round, under a source of
     * the reversal's own. While one reversal stands, no other is accepted, whatever its
     * source. Once that one is itself reversed, the entry can be reversed again.
     *
     * Throws `Psl\Exception\InvariantViolationException` when `$original` moves other
     * money than this ledger posted for its source or lacks the `reverses` it was posted
     * with, or when `$source` is the original's own or a transaction's.
     *
     * @param JournalEntry $original the entry as it was posted; its date is not compared
     * @param JournalSource $source what the reversal posts, such as a cancellation
     *
     * @throws SourceAlreadyPosted when this reversal is already posted, as it is when a message is redelivered
     * @throws SourcePostedDifferently when `$source` already posted something else
     * @throws EntryNotPosted when this ledger has not posted the original
     * @throws EntryAlreadyReversed when another posting already undoes the original
     * @throws EntryPartlyCorrected when another posting corrects the original without undoing it
     * @throws LedgerNotReloaded when this same object recorded the original, the reversal or an earlier
     *                           correction, so it may not be saved
     *
     * @return Result<JournalSource, ClosedAccountingPeriod> `Ok` with `$source`, or `Err` when `$occurredAt` is
     *         in a closed period, as for {@see recordTransaction()}
     */
    #[\NoDiscard('an Err means nothing was recorded')]
    public function reverse(JournalEntry $original, JournalSource $source, Instant $occurredAt): Result;

    /**
     * Sign the books off for a period. From then on the ledger refuses anything
     * dated before {@see AccountingPeriod::$closesAt}, whatever route it arrives
     * by, so the numbers the period was closed with stay reproducible.
     *
     * @throws \Psl\Exception\InvariantViolationException when the close does not move the boundary forward. Deliberately
     * a throw and not a `Result`: nothing arrives late here, so a repeated close is a
     * mistake in the caller rather than an expected outcome.
     */
    public function closePeriod(AccountingPeriod $period): void;
}
