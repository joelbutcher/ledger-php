<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use Brick\DateTime\Instant;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\EntryAlreadyReversed;
use JoelButcher\Ledger\Contracts\EntryNotPosted;
use JoelButcher\Ledger\Contracts\EntryPartlyCorrected;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerNotReloaded;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Contracts\SourcePostedDifferently;
use JoelButcher\Ledger\Contracts\Transaction;
use Psl;
use Psl\Exception\InvariantViolationException;

/**
 * The preconditions for each command on the ledger. The aggregate calls one of
 * these, then records; a refusal throws and leaves nothing recorded: a
 * `Psl\invariant()` where nobody would handle the case, and an exception of its own
 * where a caller must tell it apart.
 *
 * Every check here is a programmer-error invariant: your posting policy builds
 * the entry and your outbox deduplicates the source, so a mismatched entry or a
 * second recording of the same source means broken wiring. The second recording
 * has a class of its own, {@see SourceAlreadyPosted}, so a consumer can tell a
 * redelivered message from the rest. It is thrown only when the posting is certainly
 * in the stored books; {@see SourcePostedDifferently} and {@see LedgerNotReloaded}
 * are the cases that only look like a repeat. The aggregate keeps what each source
 * posted, and passes it in.
 *
 * Whether the source is free is asked as soon as the entry is known to belong to
 * it, before any rule about what may be recorded today. Those rules change: a type
 * is retired, or a check is added. A posting already in the books must still be
 * reported as a repeat, or its redelivered message would fail forever.
 *
 * Recording a transaction also asks
 * {@see TransactionTypeRegistry::assertRecordable()} whether its type would
 * replay as itself and whether its codec can store it. The registry asks the
 * same question when the fact is serialized, but that is after `recordThat()`:
 * by then the aggregate has opened accounts, recorded the fact and advanced its
 * version, and a repository that writes message by message would already have
 * stored the `AccountOpened` rows. Asking here is what lets the refusal leave the
 * buffer empty.
 *
 * The closed-period check is deliberately not among these, and the aggregate runs
 * it after all of them, {@see accountsToOpen()} included. It answers with a value
 * ({@see LedgerPostingRules::periodRefusal()}), and a value must never mask a
 * programmer error. Otherwise a redelivered message for an entry already recorded,
 * in a period since closed, would come back as `Err(ClosedAccountingPeriod)`, and a
 * caller doing the documented thing with it (re-dating into an open period and
 * posting) would double-post a fact the ledger already holds.
 *
 * @internal
 */
final class LedgerPolicy
{
    /**
     * @param ?string $postedFingerprint the {@see EntryFingerprint} of what the entry's source already posted,
     *                                   or null when it has posted nothing
     * @param bool $recordedHere whether that posting was recorded by this ledger object, rather than loaded
     * @param TransactionTypeRegistry $types the registry the ledger's transactions are stored through
     *
     * @return Transaction the fact to record: the transaction as its codec reads it back, which is what every
     *                     check here was made on. The one passed in may still change before it is saved.
     */
    public static function assertCanRecordTransaction(
        Transaction $transaction,
        JournalEntry $entry,
        ?string $postedFingerprint,
        bool $recordedHere,
        TransactionTypeRegistry $types,
    ): Transaction {
        LedgerPostingRules::assertPostsTransaction($transaction, $entry);
        self::assertSourceIsFree($entry, $postedFingerprint, $recordedHere);

        // Before the codec is asked: it would refuse the same amount, and the message would blame the codec.
        LedgerPostingRules::assertAmountsReadBack($entry);

        $fact = $types->assertRecordable($transaction);
        LedgerPostingRules::assertPostsTransaction($fact, $entry);
        LedgerPostingRules::assertMovesMoney($fact);

        return $fact;
    }

    /**
     * @param ?string $postedFingerprint see {@see self::assertCanRecordTransaction()}
     * @param bool $recordedHere see {@see self::assertCanRecordTransaction()}
     */
    public static function assertCanRecordEntry(
        JournalSource $source,
        JournalEntry $entry,
        ?string $postedFingerprint,
        bool $recordedHere,
    ): void {
        LedgerPostingRules::assertBacksEventSource($source, $entry);
        self::assertSourceIsFree($entry, $postedFingerprint, $recordedHere);
        LedgerPostingRules::assertAmountsReadBack($entry);
    }

    /**
     * Run this after {@see assertCanRecordEntry()} has found the reversal's own source
     * free, so a redelivered reversal is reported as a repeat and not as a second one.
     *
     * @param ?string $postedFingerprint the {@see EntryFingerprint} of what the original's source posted, or null
     * @param Corrections $corrections what this ledger has posted to correct its entries
     * @param array<string, true> $sourcesRecordedHere the keys of the sources this ledger object recorded
     */
    public static function assertCanReverse(
        JournalEntry $original,
        ?string $postedFingerprint,
        Corrections $corrections,
        array $sourcesRecordedHere,
    ): void {
        if ($postedFingerprint === null) {
            throw new EntryNotPosted($original->source);
        }

        self::assertRecordedElsewhere($original->source, $sourcesRecordedHere);

        Psl\invariant(
            $postedFingerprint === EntryFingerprint::of($original),
            'The entry to reverse is not the one that %s:%s posted: it moves other money, or reverses another entry. '
            . 'Pass the entry as it was posted.',
            $original->source->type->value,
            $original->source->reference,
        );

        $reversedBy = $corrections->fullReversalOf($original->source);

        if ($reversedBy !== null) {
            self::assertRecordedElsewhere($reversedBy, $sourcesRecordedHere);

            throw new EntryAlreadyReversed($original->source, $reversedBy);
        }

        $correctedBy = $corrections->correctionOf($original->source);

        if ($correctedBy !== null) {
            self::assertRecordedElsewhere($correctedBy, $sourcesRecordedHere);

            throw new EntryPartlyCorrected($original->source, $correctedBy);
        }
    }

    public static function assertCanClosePeriod(AccountingPeriod $period, ?Instant $closedThrough): void
    {
        LedgerPostingRules::assertCloseMovesForward($period, $closedThrough);
    }

    /**
     * Decides which accounts an entry opens, having first validated *every* line's
     * classification against both the already-open accounts and the accounts opened
     * earlier in the same entry.
     *
     * Validate the whole entry before opening anything. Deciding line by line would
     * let an entry whose first line opens a fresh account and whose second line
     * reclassifies an open one throw after an `AccountOpened` event had already been
     * recorded, writing a refused command into permanent history. Returning the
     * accounts to open, rather than opening them, leaves the aggregate nothing to do
     * but record once the decision is complete.
     *
     * A code referenced twice in one entry is checked against its first occurrence
     * and opened only once.
     *
     * @throws InvariantViolationException when a line reclassifies an account that is already open
     *
     * @param array<string, AccountType> $openedAccounts account code => classification, as the stream left it
     *
     * @return list<AccountReference> the accounts to open, deduplicated, in the order the entry first references them
     */
    public static function accountsToOpen(JournalEntry $entry, array $openedAccounts): array
    {
        $toOpen = [];

        foreach ($entry->lines as $line) {
            $account = $line->account;
            $existing = $openedAccounts[$account->code] ?? null;

            if ($existing !== null) {
                self::assertAccountConsistent($existing, $account->type, $account->code);

                continue;
            }

            $openedAccounts[$account->code] = $account->type;
            $toOpen[] = $account;
        }

        return $toOpen;
    }

    private static function assertAccountConsistent(AccountType $existing, AccountType $incoming, string $code): void
    {
        Psl\invariant(
            $existing === $incoming,
            'Account %s is already open as %s and cannot be reclassified as %s.',
            $code,
            $existing->value,
            $incoming->value,
        );
    }

    /**
     * @param array<string, true> $sourcesRecordedHere see {@see self::assertCanReverse()}
     */
    private static function assertRecordedElsewhere(JournalSource $source, array $sourcesRecordedHere): void
    {
        if ($sourcesRecordedHere[SourceKey::of($source)] ?? false) {
            throw new LedgerNotReloaded($source);
        }
    }

    /**
     * A posting this object recorded may never have been saved, so that is asked
     * first: after a reload, either of the other two answers may turn out wrong.
     */
    private static function assertSourceIsFree(
        JournalEntry $entry,
        ?string $postedFingerprint,
        bool $recordedHere,
    ): void {
        if ($postedFingerprint === null) {
            return;
        }

        if ($recordedHere) {
            throw new LedgerNotReloaded($entry->source);
        }

        if ($postedFingerprint !== EntryFingerprint::of($entry)) {
            throw new SourcePostedDifferently($entry->source);
        }

        throw new SourceAlreadyPosted($entry->source);
    }
}
