<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerNotReloaded;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Contracts\SourcePostedDifferently;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use JoelButcher\Ledger\Core\EntryFingerprint;
use JoelButcher\Ledger\Core\LedgerPolicy;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransaction;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\NamedType;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Transfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\UnstoredFeeCodec;
use JoelButcher\Ledger\Tests\Contract\Fixtures\UnstoredFeeTransfer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;
use Psl\Str;

#[CoversClass(LedgerPolicy::class)]
#[CoversClass(LedgerNotReloaded::class)]
#[CoversClass(SourceAlreadyPosted::class)]
#[CoversClass(SourcePostedDifferently::class)]
final class LedgerPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        Books::register();
    }

    // --- closing a period ---
    //
    // The posting-side period check is NOT here: it answers with a value, so it
    // lives on LedgerPostingRules and the aggregate branches on it. Closing is an
    // ordinary precondition and stays where every other one is.

    #[Test]
    public function aPeriodMayBeClosedOnAnUnclosedLedger(): void
    {
        LedgerPolicy::assertCanClosePeriod(new AccountingPeriod('2025-12', Instant::of(1_767_225_600)), null);
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function reClosingAPeriodAlreadyClosedIsRefusedRatherThanIgnored(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'The ledger is already closed through 2026-01-01T00:00:00Z; a close must move forward.',
        );

        LedgerPolicy::assertCanClosePeriod(
            new AccountingPeriod('2025-12', Instant::of(1_767_225_600)),
            Instant::of(1_767_225_600),
        );
    }

    #[Test]
    public function aTransactionThatMatchesAndIsUnrecordedIsRecordedAsACopy(): void
    {
        $transaction = $this->transaction();
        $fact = LedgerPolicy::assertCanRecordTransaction(
            $transaction,
            $this->matchingEntry(),
            null,
            false,
            TransactionTypeRegistry::global(),
        );

        self::assertNotSame($transaction, $fact);
        self::assertEquals($transaction, $fact);
    }

    /**
     * The entry is right, because each side moves the amount plus a fee, so only the
     * check on the fact's own amount can refuse it.
     */
    #[Test]
    public function aTransactionWithANegativeAmountIsRefusedEvenWhenItsEntryIsRight(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage("The transaction's amount is GBP -10.00");

        LedgerPolicy::assertCanRecordTransaction(
            new MemoTransaction(
                TransactionId::fromString('txn-1'),
                new MemoTransfer(),
                Money::of('-10.00', 'GBP'),
                'a memo',
                Instant::of(1_750_000_000),
                Money::of('52.00', 'GBP'),
            ),
            $this->matchingEntry(),
            null,
            false,
            TransactionTypeRegistry::global(),
        );
    }

    #[Test]
    public function aTransactionWhoseSourceIsAlreadyRecordedIsRejected(): void
    {
        $this->expectException(SourceAlreadyPosted::class);
        $this->expectExceptionMessage('A journal entry for source transaction:txn-1 has already been recorded.');

        $entry = $this->matchingEntry();

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(),
            $entry,
            EntryFingerprint::of($entry),
            false,
            TransactionTypeRegistry::global(),
        );
    }

    /**
     * The registry check runs here, in the guard, and not only when the fact is
     * serialized: by then the aggregate has opened accounts and recorded it. The
     * entry matches and the source is unrecorded, so only the type can refuse.
     */
    #[Test]
    public function aTransactionOfAnUnregisteredTypeIsRefusedBeforeItIsRecorded(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('its wire name "never_registered" is not registered');

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(new NamedType('never_registered')),
            $this->matchingEntry(),
            null,
            false,
            TransactionTypeRegistry::global(),
        );
    }

    /**
     * A type reusing a registered wire name would replay as the registered type,
     * which may post the other way, so it is refused before it is recorded, too.
     */
    #[Test]
    public function aTransactionWhoseTypeReusesARegisteredWireNameIsRefusedBeforeItIsRecorded(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('its wire name "test_transfer" is registered to ' . Transfer::class);

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(new NamedType('test_transfer')),
            $this->matchingEntry(),
            null,
            false,
            TransactionTypeRegistry::global(),
        );
    }

    /**
     * A fact the codec registered for its name cannot store would be recorded and
     * then fail to serialize, so it is refused before it is recorded.
     */
    #[Test]
    public function aTransactionItsCodecCannotStoreIsRefusedBeforeItIsRecorded(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('it does not support ' . PostedTransaction::class);

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(new MemoTransfer()),
            $this->matchingEntry(),
            null,
            false,
            TransactionTypeRegistry::global(),
        );
    }

    #[Test]
    public function anEventBackedEntryThatIsUnrecordedCanBeRecorded(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');

        LedgerPolicy::assertCanRecordEntry($source, $this->entry($source), null, false);
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function anEventBackedEntryWhoseSourceIsAlreadyRecordedIsRejected(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');

        $this->expectException(SourceAlreadyPosted::class);
        $this->expectExceptionMessage(
            'A journal entry for source event:acme.sale.agreed:sale-1 has already been recorded.',
        );

        $entry = $this->entry($source);

        LedgerPolicy::assertCanRecordEntry($source, $entry, EntryFingerprint::of($entry), false);
    }

    #[Test]
    public function aSourceThatPostedDifferentMoneyIsNotReportedAsARepeat(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');

        try {
            LedgerPolicy::assertCanRecordEntry($source, $this->entry($source), 'another fingerprint', false);
            self::fail('A source already posted must be refused.');
        } catch (SourcePostedDifferently $refusal) {
            self::assertSame($source, $refusal->source);
            self::assertSame(
                'Source event:acme.sale.agreed:sale-1 already posted different money, and a source can be posted '
                . 'only once.',
                $refusal->getMessage(),
            );
        }
    }

    #[Test]
    public function aTransactionWhoseSourcePostedDifferentMoneyIsNotReportedAsARepeat(): void
    {
        $this->expectException(SourcePostedDifferently::class);

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(),
            $this->matchingEntry(),
            'another fingerprint',
            false,
            TransactionTypeRegistry::global(),
        );
    }

    /**
     * Whatever the source posted: it may not have been saved, so neither of the
     * other refusals can be trusted until the ledger is loaded again.
     */
    #[Test]
    public function aSourceThisLedgerObjectRecordedAsksForAReload(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');
        $entry = $this->entry($source);

        foreach ([EntryFingerprint::of($entry), 'another fingerprint'] as $posted) {
            try {
                LedgerPolicy::assertCanRecordEntry($source, $entry, $posted, true);
                self::fail('A source already recorded must be refused.');
            } catch (LedgerNotReloaded $refusal) {
                self::assertSame($source, $refusal->source);
                self::assertSame(
                    'Source event:acme.sale.agreed:sale-1 was recorded on this ledger object, which cannot tell '
                    . 'whether it was saved. Load the ledger again first.',
                    $refusal->getMessage(),
                );
            }
        }
    }

    #[Test]
    public function aTransactionThisLedgerObjectRecordedAsksForAReload(): void
    {
        $entry = $this->matchingEntry();

        $this->expectException(LedgerNotReloaded::class);

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(),
            $entry,
            EntryFingerprint::of($entry),
            true,
            TransactionTypeRegistry::global(),
        );
    }

    #[Test]
    public function aTransactionIsRefusedAnEntryThatDoesNotPostIt(): void
    {
        // Unrecorded, so only the posting-consistency half of the precondition can refuse it.
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry does not belong to the transaction being recorded.');

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(),
            $this->entry(JournalSource::fromTransaction(TransactionId::fromString('txn-2'))),
            null,
            false,
            TransactionTypeRegistry::global(),
        );
    }

    /**
     * A source already posted answers "a repeat" only for an entry that belongs to the
     * transaction, or a caller's mix-up would be acknowledged as a redelivery.
     */
    #[Test]
    public function anotherTransactionsPostedEntryIsNotReportedAsARepeat(): void
    {
        $entry = $this->entry(JournalSource::fromTransaction(TransactionId::fromString('txn-2')));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry does not belong to the transaction being recorded.');

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(),
            $entry,
            EntryFingerprint::of($entry),
            false,
            TransactionTypeRegistry::global(),
        );
    }

    /**
     * The entry matches the caller's fact, whose fee its codec never writes. The fact
     * that replay reads would post less than the entry stored beside it.
     */
    #[Test]
    public function anEntryThatMatchesOnlyWhatTheCodecDoesNotStoreIsRefused(): void
    {
        TransactionTypeRegistry::registerApplication(new UnstoredFeeCodec(), new UnstoredFeeTransfer());

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry total does not match the transaction amount.');

        LedgerPolicy::assertCanRecordTransaction(
            new MemoTransaction(
                TransactionId::fromString('txn-1'),
                new UnstoredFeeTransfer(),
                Money::of('40.00', 'GBP'),
                'a memo',
                Instant::of(1_750_000_000),
                Money::of('2.00', 'GBP'),
            ),
            $this->matchingEntry(),
            null,
            false,
            TransactionTypeRegistry::global(),
        );
    }

    #[Test]
    public function anEventBackedEntryIsRefusedATransactionSource(): void
    {
        $source = JournalSource::fromTransaction(TransactionId::fromString('txn-1'));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('Transaction-backed entries must be recorded through recordTransaction().');

        LedgerPolicy::assertCanRecordEntry($source, $this->entry($source), null, false);
    }

    /**
     * The transaction itself stores correctly, so only the check on the entry's own
     * amounts can refuse it.
     */
    #[Test]
    public function aTransactionWhoseEntryWouldNotReadBackIsRefused(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry posts GBP 42.0000, which would not read back');

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(),
            $this->fourDecimalEntry(JournalSource::fromTransaction(TransactionId::fromString('txn-1'))),
            null,
            false,
            TransactionTypeRegistry::global(),
        );
    }

    #[Test]
    public function anEventBackedEntryThatWouldNotReadBackIsRefused(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('The journal entry posts GBP 42.0000, which would not read back');

        LedgerPolicy::assertCanRecordEntry($source, $this->fourDecimalEntry($source), null, false);
    }

    #[Test]
    public function anEntryOpensEveryAccountItReferencesForTheFirstTime(): void
    {
        $toOpen = LedgerPolicy::accountsToOpen($this->matchingEntry(), []);

        self::assertEquals(
            [
                new AccountReference(AccountType::Asset, 'receivable'),
                new AccountReference(AccountType::Income, 'revenue'),
            ],
            $toOpen,
        );
    }

    /**
     * The already-open line is skipped and the walk continues, rather than the entry
     * stopping at the first account it does not need to open.
     */
    #[Test]
    public function anAccountKeepsItsClassificationAndIsNotOpenedTwice(): void
    {
        $toOpen = LedgerPolicy::accountsToOpen($this->matchingEntry(), [
            'receivable' => AccountType::Asset,
        ]);

        self::assertEquals([new AccountReference(AccountType::Income, 'revenue')], $toOpen);
    }

    #[Test]
    public function anEntryReferencingNoNewAccountOpensNothing(): void
    {
        $toOpen = LedgerPolicy::accountsToOpen($this->matchingEntry(), [
            'receivable' => AccountType::Asset,
            'revenue' => AccountType::Income,
        ]);

        self::assertSame([], $toOpen);
    }

    #[Test]
    public function anAccountCannotBeReclassified(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(Str\format(
            'Account receivable is already open as %s and cannot be reclassified as %s.',
            AccountType::Income->value,
            AccountType::Asset->value,
        ));

        LedgerPolicy::accountsToOpen($this->matchingEntry(), [
            'receivable' => AccountType::Income,
        ]);
    }

    /**
     * The regression this whole-entry pass exists for. The earlier line opens a fresh
     * account and the later one reclassifies an open code: deciding per line as the
     * aggregate walked it recorded `bank` before refusing, leaving
     * an `AccountOpened` event in permanent history on a refusing path.
     */
    #[Test]
    public function aReclassifyingLineIsRejectedEvenWhenAnEarlierLineWouldOpenAFreshAccount(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('Account receivable is already open as asset');

        LedgerPolicy::accountsToOpen(
            $this->entryOf(
                JournalLine::debit(new AccountReference(AccountType::Asset, 'bank'), Money::of('42.00', 'GBP')),
                JournalLine::credit(
                    new AccountReference(AccountType::Liability, 'receivable'),
                    Money::of('42.00', 'GBP'),
                ),
            ),
            ['receivable' => AccountType::Asset],
        );
    }

    /**
     * A code referenced twice inside one entry is checked against its own first
     * occurrence, not only against the stream — and opened once.
     */
    #[Test]
    public function anAccountReferencedTwiceWithinOneEntryIsOpenedOnlyOnce(): void
    {
        $toOpen = LedgerPolicy::accountsToOpen(
            $this->entryOf(
                JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of('30.00', 'GBP')),
                JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of('12.00', 'GBP')),
                JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('42.00', 'GBP')),
            ),
            [],
        );

        self::assertEquals(
            [
                new AccountReference(AccountType::Asset, 'receivable'),
                new AccountReference(AccountType::Income, 'revenue'),
            ],
            $toOpen,
        );
    }

    #[Test]
    public function anEntryThatContradictsItselfAboutAnAccountIsRejected(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('Account receivable is already open as asset');

        LedgerPolicy::accountsToOpen(
            $this->entryOf(
                JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of('42.00', 'GBP')),
                JournalLine::credit(
                    new AccountReference(AccountType::Liability, 'receivable'),
                    Money::of('42.00', 'GBP'),
                ),
            ),
            [],
        );
    }

    private function transaction(?TransactionType $type = null): PostedTransaction
    {
        return new PostedTransaction(
            TransactionId::fromString('txn-1'),
            $type ?? new Transfer(),
            Money::of('42.00', 'GBP'),
            new Provenance('invoice', 'inv_1'),
            Instant::of(1_750_000_000),
        );
    }

    private function matchingEntry(): JournalEntry
    {
        return $this->entry(JournalSource::fromTransaction(TransactionId::fromString('txn-1')));
    }

    private function entry(JournalSource $source, ?Instant $occurredAt = null): JournalEntry
    {
        return JournalEntry::of($source, $occurredAt ?? Instant::of(1_750_000_000), new Vector([
            JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of('42.00', 'GBP')),
            JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('42.00', 'GBP')),
        ]));
    }

    private function fourDecimalEntry(JournalSource $source): JournalEntry
    {
        $amount = Money::of('42.00', new Currency('GBP', 826, 'Pound Sterling', 4));

        return JournalEntry::of($source, Instant::of(1_750_000_000), new Vector([
            JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), $amount),
            JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), $amount),
        ]));
    }

    /**
     * Account classification is all `accountsToOpen()` reads, so these entries vary the
     * lines and keep one arbitrary source.
     */
    private function entryOf(JournalLine ...$lines): JournalEntry
    {
        return JournalEntry::of(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            Instant::of(1_750_000_000),
            new Vector($lines),
        );
    }
}
