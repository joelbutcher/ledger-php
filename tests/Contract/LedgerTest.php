<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerAggregateRoot;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use JoelButcher\Ledger\Core\Events\AccountingPeriodClosed;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Testing\Scenario\AggregateScenario;
use JoelButcher\Ledger\Tests\Contract\Fixtures\AnotherPackage;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransaction;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MisnamedTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MisnamingCodec;
use JoelButcher\Ledger\Tests\Contract\Fixtures\NamedType;
use JoelButcher\Ledger\Tests\Contract\Fixtures\RetiredTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Transfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\TransferReversal;
use NoDiscard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;
use ReflectionMethod;

#[CoversClass(Ledger::class)]
final class LedgerTest extends TestCase
{
    private const int AT = Books::AT;
    private const int JANUARY_ENDS = 1_769_904_000; // 2026-02-01T00:00:00Z
    private const int FEBRUARY_ENDS = 1_772_323_200; // 2026-03-01T00:00:00Z
    private const int AFTER_JANUARY = 1_771_113_600; // 2026-02-15T00:00:00Z

    protected function setUp(): void
    {
        Books::register();
    }

    /**
     * `open()` records nothing (it only names the stream), so a scenario with no
     * `given()` events is exactly a freshly opened ledger.
     *
     * @return AggregateScenario<Ledger>
     */
    private static function scenario(string $id = 'ledger-1'): AggregateScenario
    {
        return AggregateScenario::for(Ledger::class, LedgerId::fromString($id));
    }

    private static function january(): AccountingPeriod
    {
        return new AccountingPeriod('2026-01', Instant::of(self::JANUARY_ENDS));
    }

    /**
     * A balanced entry for the transaction's source, deliberately parameterised on
     * amount and timestamp so a *contradictory* posting can be built.
     */
    private static function entryFor(Transaction $transaction, Money $amount, Instant $occurredAt): JournalEntry
    {
        return JournalEntry::of(JournalSource::fromTransaction($transaction->id()), $occurredAt, new Vector([
            JournalLine::debit(Books::cash(), $amount),
            JournalLine::credit(Books::receivable(), $amount),
        ]));
    }

    /**
     * A fact whose posting moves its amount plus a fee it also owes, so each side
     * totals more than its amount.
     */
    private static function transferWithAFee(): MemoTransaction
    {
        return new MemoTransaction(
            TransactionId::fromString('txn-fee'),
            new MemoTransfer(),
            Books::gbp('70.00'),
            'with a fee',
            Instant::of(self::AT),
            Books::gbp('2.50'),
        );
    }

    // --- Prior facts, for replay -------------------------------------------

    /**
     * The stream a recorded transfer leaves behind: both accounts opened in line
     * order, the fact, then the entry. Replayed rather than re-commanded so the
     * `apply*` folds the next command is judged against are the ones under test.
     *
     * @return list<object>
     */
    private static function transferRecorded(PostedTransaction $transaction): array
    {
        return [
            new AccountOpened(Books::cash()),
            new AccountOpened(Books::receivable()),
            new TransactionRecorded($transaction),
            new JournalEntryPosted(Books::posted($transaction)),
        ];
    }

    /**
     * The stream an event-backed sale leaves behind: no transaction fact, because
     * there is no transaction.
     *
     * @param non-empty-string $reference
     *
     * @return list<object>
     */
    private static function saleRecorded(string $reference): array
    {
        return [
            new AccountOpened(Books::receivable()),
            new AccountOpened(Books::sales()),
            new JournalEntryPosted(Books::sale($reference)),
        ];
    }

    // --- Recording ---------------------------------------------------------

    /**
     * A codec that writes the wrong `type` is refused before anything is recorded.
     * If the ledger only found out when the fact was serialized, the root would
     * already have moved: state and version advanced for a fact that can never be
     * saved.
     */
    #[Test]
    public function aFactItsCodecWouldStoreUnderTheWrongTypeIsRefusedBeforeAnythingIsRecorded(): void
    {
        TransactionTypeRegistry::registerPackage(
            new AnotherPackage('acme/misnamed', [new MisnamedTransfer()], [], new MisnamingCodec()),
        );
        $ledger = Ledger::open(LedgerId::fromString('ledger-1'));
        $transaction = Books::transfer('txn-misnamed', type: new MisnamedTransfer());

        try {
            $ledger->recordTransaction($transaction, Books::posted($transaction))->expect('open');
            self::fail('A fact its codec would store under the wrong type must be refused.');
        } catch (UnsupportedTransactionType $refusal) {
            self::assertStringContainsString('"type" is not that wire name', $refusal->getMessage());
        }

        self::assertSame(0, $ledger->aggregateRootVersion());
        self::assertSame([], $ledger->releaseEvents());

        $retry = $ledger->recordTransaction(Books::transfer('txn-after'), Books::posted(Books::transfer('txn-after')));

        self::assertTrue($retry->isOk(), 'The refused fact left no trace, so the next one is recorded as usual.');
        self::assertSame(4, $ledger->aggregateRootVersion());
    }

    #[Test]
    public function recordingATransactionOpensItsAccountsThenRecordsTheFactThenPostsTheEntry(): void
    {
        $transaction = Books::transfer('txn-1');

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, Books::posted($transaction)))
            // Exhaustive and ordered: an account is opened per line before either fact
            // is posted, so no entry ever references an account the stream has not
            // opened, and the transaction fact precedes the posting it justifies.
            ->then(
                new AccountOpened(Books::cash()),
                new AccountOpened(Books::receivable()),
                new TransactionRecorded($transaction),
                new JournalEntryPosted(Books::posted($transaction)),
            );
    }

    #[Test]
    public function aReversingTypePostsTheSameAccountsTheOtherWayRound(): void
    {
        $transaction = Books::transfer('txn-2', type: new TransferReversal());

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, Books::posted($transaction)))
            ->then(
                new AccountOpened(Books::receivable()),
                new AccountOpened(Books::cash()),
                new TransactionRecorded($transaction),
                new JournalEntryPosted(Books::posted($transaction)),
            );
    }

    #[Test]
    public function aSuccessfulPostingAnswersWithTheSourceItWasRecordedUnder(): void
    {
        // Returned rather than re-derived: the source is the ledger's dedup key for
        // the posting, and an outbox needs it without rebuilding the string.
        $transaction = Books::transfer('txn-1');

        self::scenario()
            ->when(static function (Ledger $ledger) use ($transaction): void {
                $source = $ledger
                    ->recordTransaction($transaction, Books::posted($transaction))
                    ->expect('an open ledger accepts a well-formed posting');

                self::assertInstanceOf(JournalSource::class, $source);
                self::assertTrue($source->equals(JournalSource::fromTransaction($transaction->id)));
            })
            ->andReleased(static function (array $released): void {
                self::assertCount(4, $released, 'Ok is not a licence to record nothing.');
            });
    }

    /**
     * A fact that owes more than its amount on each side, as its own
     * {@see Transaction::amountPerSide()} says, is recorded with the extra line.
     */
    #[Test]
    public function aFactWhoseSidesTotalMoreThanItsAmountIsRecordedWithEveryLinePosted(): void
    {
        $transaction = self::transferWithAFee();
        $entry = JournalEntry::of(JournalSource::fromTransaction($transaction->id), Instant::of(self::AT), new Vector([
            JournalLine::debit(Books::cash(), Books::gbp('72.50')),
            JournalLine::credit(Books::receivable(), Books::gbp('70.00')),
            JournalLine::credit(Books::fees(), Books::gbp('2.50')),
        ]));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $entry))
            ->then(
                new AccountOpened(Books::cash()),
                new AccountOpened(Books::receivable()),
                new AccountOpened(Books::fees()),
                new TransactionRecorded($transaction),
                new JournalEntryPosted($entry),
            );
    }

    #[Test]
    public function aFactWhoseSidesTotalMoreThanItsAmountIsRefusedWhenPostedAsItsAmountAlone(): void
    {
        $transaction = self::transferWithAFee();

        // Balanced, for the right amount, source and time, but it drops the fee the
        // fact says each side also moves.
        $flat = self::entryFor($transaction, Books::gbp('70.00'), Instant::of(self::AT));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $flat))
            ->thenFailsWith(InvariantViolationException::class, 'total does not match the transaction amount');
    }

    #[Test]
    public function itPersistsAnEventBackedEntryWhichHasNoBackingTransaction(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');
        $entry = Books::sale('acme.sale.agreed:sale-1');

        self::scenario()
            // Typed as the domain contract, the way every handler holds it, so this
            // exercises {@see LedgerAggregateRoot::recordEntry()} rather than the
            // concrete root's method.
            ->when(static fn(LedgerAggregateRoot $ledger) => $ledger->recordEntry($source, $entry))
            // 2 AccountOpened + 1 JournalEntryPosted, and NO TransactionRecorded: an
            // event-backed entry has no transaction fact to record, and an exhaustive
            // expectation is what proves one is not invented.
            ->then(
                new AccountOpened(Books::receivable()),
                new AccountOpened(Books::sales()),
                new JournalEntryPosted($entry),
            );
    }

    #[Test]
    public function anAccountReferencedTwiceIsOpenedOnlyOnce(): void
    {
        $first = Books::transfer('txn-1');
        $second = Books::transfer('txn-2');

        self::scenario()
            ->given(...self::transferRecorded($first))
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($second, Books::posted($second)))
            // The second transfer posts to the same two accounts and opens neither
            // again: exactly its own fact and entry, nothing else.
            ->then(new TransactionRecorded($second), new JournalEntryPosted(Books::posted($second)));
    }

    // --- The accounting period ---------------------------------------------

    #[Test]
    public function closingAPeriodRecordsTheCloseAndNothingElse(): void
    {
        self::scenario()
            ->when(static fn(LedgerAggregateRoot $ledger) => $ledger->closePeriod(self::january()))
            ->then(new AccountingPeriodClosed(self::january()));
    }

    #[Test]
    public function aLedgerClosedThroughJanuaryRefusesAnEntryDatedBeforeIt(): void
    {
        $transaction = Books::transfer('txn-1');

        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            // Asserting inside when() is the DSL's documented pattern for a command
            // that answers with a Result rather than throwing.
            ->when(static function (Ledger $ledger) use ($transaction): void {
                $refusal = $ledger
                    ->recordTransaction($transaction, Books::posted($transaction))
                    ->expectErr('a ledger closed through January refuses an earlier entry');

                self::assertInstanceOf(ClosedAccountingPeriod::class, $refusal);
                // The boundary comes back as data, not prose: it is what the caller
                // needs to choose an open period to re-date into.
                self::assertTrue($refusal->closedThrough->isEqualTo(Instant::of(self::JANUARY_ENDS)));
                self::assertTrue($refusal->occurredAt->isEqualTo(Instant::of(self::AT)));
            })
            // The recorded-nothing half of a refusal. A refusal that had already opened
            // the entry's accounts would write an AccountOpened event into permanent
            // history on a path that recorded nothing else, and a Result refusal
            // returns rather than throwing, so thenFailsWith() cannot check it; this does.
            ->thenNothingHappened();
    }

    #[Test]
    public function aClosedPeriodRefusesAnEventBackedPostingToo(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');

        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->when(static function (LedgerAggregateRoot $ledger) use ($source): void {
                self::assertInstanceOf(
                    ClosedAccountingPeriod::class,
                    $ledger->recordEntry($source, Books::sale('acme.sale.agreed:sale-1'))->expectErr('closed'),
                );
            })
            ->thenNothingHappened();
    }

    #[Test]
    public function aRedeliveredEntryInASinceClosedPeriodThrowsRatherThanAnsweringWithARefusal(): void
    {
        // Order matters now that the refusal is a value. A caller doing the
        // documented thing with Err(ClosedAccountingPeriod), re-dating into an open
        // period and posting, would DOUBLE-POST a fact the ledger already holds. So
        // the already-recorded guard runs first and throws, loudly.
        $transaction = Books::transfer('txn-1');

        self::scenario()
            ->given(...self::transferRecorded($transaction), ...[new AccountingPeriodClosed(self::january())])
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, Books::posted($transaction)))
            ->thenFailsWith(SourceAlreadyPosted::class, 'has already been recorded');
    }

    #[Test]
    public function aClosedLedgerStillAcceptsAPostingDatedAfterTheClose(): void
    {
        // Closing stops the books moving BEHIND the boundary; it does not stop the
        // ledger. A close that froze everything would be a bug nobody notices until
        // the first of the month.
        $transaction = Books::transfer('txn-later', at: self::AFTER_JANUARY);

        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, Books::posted($transaction)))
            ->then(
                new AccountOpened(Books::cash()),
                new AccountOpened(Books::receivable()),
                new TransactionRecorded($transaction),
                new JournalEntryPosted(Books::posted($transaction)),
            );
    }

    #[Test]
    public function anEntryDatedExactlyAtTheCloseBelongsToTheNextPeriod(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');
        $entry = Books::sale('acme.sale.agreed:sale-1', at: self::JANUARY_ENDS);

        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->when(static fn(Ledger $ledger) => $ledger->recordEntry($source, $entry))
            ->then(
                new AccountOpened(Books::receivable()),
                new AccountOpened(Books::sales()),
                new JournalEntryPosted($entry),
            );
    }

    #[Test]
    public function closingTheSamePeriodTwiceIsRefusedRatherThanIgnored(): void
    {
        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->when(static fn(LedgerAggregateRoot $ledger) => $ledger->closePeriod(self::january()))
            ->thenFailsWith(InvariantViolationException::class, 'must move forward');
    }

    #[Test]
    public function closesRunForwardAcrossPeriods(): void
    {
        $february = new AccountingPeriod('2026-02', Instant::of(self::FEBRUARY_ENDS));

        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->when(static fn(LedgerAggregateRoot $ledger) => $ledger->closePeriod($february))
            ->then(new AccountingPeriodClosed($february));
    }

    // --- Refusals ----------------------------------------------------------

    #[Test]
    public function recordEntryRejectsATransactionBackedSource(): void
    {
        $transaction = Books::transfer('txn-1');

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordEntry(
                JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
                Books::posted($transaction),
            ))
            ->thenFailsWith(InvariantViolationException::class, 'must be recorded through recordTransaction()');
    }

    /**
     * A type replay could not read back is refused before anything is recorded,
     * not when the fact is serialized, by which point the accounts it opens and
     * the fact itself would already be in the buffer. The entry is otherwise
     * valid, so the empty-buffer half of `thenFailsWith()` is the assertion that
     * the registry check runs in the guard.
     */
    #[Test]
    public function aTransactionOfAnUnregisteredTypeRecordsNothing(): void
    {
        $transaction = Books::transfer('txn-1', type: new NamedType('never_registered'));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, Books::posted($transaction)))
            ->thenFailsWith(UnsupportedTransactionType::class, 'is not registered');
    }

    #[Test]
    public function aTransactionWhoseTypeReusesARegisteredWireNameRecordsNothing(): void
    {
        $transaction = Books::transfer('txn-1', type: new NamedType('test_transfer'));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, Books::posted($transaction)))
            ->thenFailsWith(UnsupportedTransactionType::class, 'is registered to ' . Transfer::class);
    }

    #[Test]
    public function aTransactionItsCodecCannotStoreRecordsNothing(): void
    {
        // The memo codec stores only memo facts, so the ledger's own fact under the
        // memo type would be recorded and then fail to serialize.
        $transaction = Books::transfer('txn-1', type: new MemoTransfer());

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, Books::posted($transaction)))
            ->thenFailsWith(UnsupportedTransactionType::class, 'it does not support ' . PostedTransaction::class);
    }

    #[Test]
    public function itRejectsAnEntryWhoseSourceDoesNotMatchTheTransaction(): void
    {
        $foreignEntry = Books::posted(Books::transfer('txn-2'));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction(Books::transfer('txn-1'), $foreignEntry))
            ->thenFailsWith(InvariantViolationException::class, 'does not belong to the transaction');
    }

    #[Test]
    public function itRejectsABalancedEntryWhoseAmountContradictsTheTransaction(): void
    {
        $transaction = Books::transfer('txn-1'); // 42.00 GBP

        // Balanced, right source and timestamp, but posts 50.00 not 42.00.
        $wrongAmount = self::entryFor($transaction, Books::gbp('50.00'), Instant::of(self::AT));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $wrongAmount))
            ->thenFailsWith(InvariantViolationException::class, 'total does not match');
    }

    #[Test]
    public function itRejectsABalancedEntryWhoseCurrencyContradictsTheTransaction(): void
    {
        $transaction = Books::transfer('txn-1'); // GBP

        $wrongCurrency = self::entryFor($transaction, Money::of('42.00', 'USD'), Instant::of(self::AT));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $wrongCurrency))
            ->thenFailsWith(InvariantViolationException::class, 'currency other than');
    }

    #[Test]
    public function itRejectsAnEntryWhoseTimestampContradictsTheTransaction(): void
    {
        $transaction = Books::transfer('txn-1');

        $wrongTime = self::entryFor($transaction, Books::gbp('42.00'), Instant::of(self::AT + 1));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $wrongTime))
            ->thenFailsWith(InvariantViolationException::class, 'timestamp does not match');
    }

    #[Test]
    public function itRejectsReopeningAnAccountCodeWithADifferentClassification(): void
    {
        // 'receivable:acme' is already open as an Asset, from the sale.
        $conflicting = JournalSource::fromEvent('acme.sale.agreed:sale-2');
        $reclassifying = JournalEntry::of($conflicting, Instant::of(self::AT), new Vector([
            JournalLine::debit(Books::sales(), Books::gbp('10.00')),
            JournalLine::credit(new AccountReference(AccountType::Liability, 'receivable:acme'), Books::gbp('10.00')),
        ]));

        self::scenario()
            ->given(...self::saleRecorded('acme.sale.agreed:sale-1'))
            ->when(static fn(Ledger $ledger) => $ledger->recordEntry($conflicting, $reclassifying))
            ->thenFailsWith(InvariantViolationException::class, 'cannot be reclassified');
    }

    /**
     * Guard-before-record across lines. Here the *first* line opens a fresh code
     * and the second reclassifies: an aggregate that walked the lines recording as
     * it went would release `AccountOpened` for `bank` and advance its version
     * before refusing, writing a bug into permanent, immutable history.
     *
     * `thenFailsWith()`'s empty-buffer half is the whole assertion here; the
     * exception type was never in doubt.
     */
    #[Test]
    public function aReclassifyingEntryRecordsNothingEvenWhenAnEarlierLineOpensAFreshAccount(): void
    {
        $conflicting = JournalSource::fromEvent('acme.sale.agreed:sale-2');
        $freshThenReclassifying = JournalEntry::of($conflicting, Instant::of(self::AT), new Vector([
            JournalLine::debit(new AccountReference(AccountType::Asset, 'bank'), Books::gbp('10.00')),
            JournalLine::credit(new AccountReference(AccountType::Liability, 'receivable:acme'), Books::gbp('10.00')),
        ]));

        self::scenario()
            ->given(...self::saleRecorded('acme.sale.agreed:sale-1'))
            ->when(static fn(Ledger $ledger) => $ledger->recordEntry($conflicting, $freshThenReclassifying))
            ->thenFailsWith(InvariantViolationException::class, 'cannot be reclassified');
    }

    #[Test]
    public function itRejectsRecordingTheSameTransactionTwiceEvenAfterReconstitution(): void
    {
        $transaction = Books::transfer('txn-1');

        self::scenario()
            // `given()` *is* reconstitution: the dedup key is rebuilt by
            // applyJournalEntryPosted during replay, not carried in command-path state.
            ->given(...self::transferRecorded($transaction))
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, Books::posted($transaction)))
            ->thenFailsWith(SourceAlreadyPosted::class, 'has already been recorded');
    }

    #[Test]
    public function aTransactionOfARetiredTypeRecordsNothing(): void
    {
        $transaction = Books::transfer('txn-1', type: new RetiredTransfer());

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, Books::posted($transaction)))
            ->thenFailsWith(UnsupportedTransactionType::class, 'is retired by');
    }

    #[Test]
    public function aFactWhosePayloadJsonCannotHoldRecordsNothing(): void
    {
        $memo = new MemoTransaction(
            TransactionId::fromString('txn-1'),
            new MemoTransfer(),
            Books::gbp('42.00'),
            "caf\xe9",
            Instant::of(self::AT),
        );

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($memo, Books::posted($memo)))
            ->thenFailsWith(UnsupportedTransactionType::class, 'cannot be stored as JSON');
    }

    #[Test]
    public function itRejectsRecordingTheSameEventSourceTwice(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');

        self::scenario()
            ->given(...self::saleRecorded('acme.sale.agreed:sale-1'))
            ->when(static fn(Ledger $ledger) => $ledger->recordEntry($source, Books::sale('acme.sale.agreed:sale-1')))
            ->thenFailsWith(
                SourceAlreadyPosted::class,
                'source event:acme.sale.agreed:sale-1 has already been recorded',
            );
    }

    /**
     * What a queue consumer does with a redelivered message: it catches this one
     * refusal and reads which source was taken.
     */
    #[Test]
    public function theRefusalOfARepeatedSourceCarriesTheSource(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');
        $id = LedgerId::fromString('ledger-1');
        $repository = self::repository();
        $ledger = $repository->retrieve($id);
        $ledger->recordEntry($source, Books::sale('acme.sale.agreed:sale-1'))->expect('open');
        $repository->persist($ledger);

        try {
            $repository->retrieve($id)->recordEntry($source, Books::sale('acme.sale.agreed:sale-1'))->expect('open');
            self::fail('A source already posted must be refused.');
        } catch (SourceAlreadyPosted $refusal) {
            self::assertTrue($refusal->source->equals($source));
        }
    }

    /**
     * An `Err` that nobody reads is a posting lost without a trace, so PHP (from
     * 8.5) and PHPStan must report a result that is ignored.
     */
    #[Test]
    public function ignoringTheResultOfAPostingIsReported(): void
    {
        foreach ([LedgerAggregateRoot::class, Ledger::class] as $class) {
            foreach (['recordTransaction', 'recordEntry'] as $method) {
                self::assertCount(
                    1,
                    new ReflectionMethod($class, $method)->getAttributes(NoDiscard::class),
                    "{$class}::{$method}() must be marked #[\\NoDiscard].",
                );
            }
        }
    }

    /**
     * Stored, this entry would leave a ledger that cannot be loaded.
     */
    #[Test]
    public function anEntryInACurrencyWithACustomScaleRecordsNothing(): void
    {
        $amount = Money::of('1.2345', new Currency('GBP', 826, 'Pound Sterling', 4));
        $source = JournalSource::fromEvent('sale:odd');
        $entry = JournalEntry::of($source, Instant::of(self::AT), new Vector([
            JournalLine::debit(Books::receivable(), $amount),
            JournalLine::credit(Books::sales(), $amount),
        ]));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordEntry($source, $entry))
            ->thenFailsWith(InvariantViolationException::class, 'would not read back from storage');
    }

    #[Test]
    public function aStoredReversalStillNamesTheEntryItReverses(): void
    {
        $sale = Books::sale('sale:1');
        $reversal = $sale->reversedAs(JournalSource::fromEvent('sale:1:reversed'), Instant::of(self::AT));

        self::scenario()
            ->given(...self::saleRecorded('sale:1'))
            ->when(static fn(Ledger $ledger) => $ledger->recordEntry($reversal->source, $reversal))
            ->then(new JournalEntryPosted($reversal));

        self::assertEquals(
            $sale->source,
            JournalEntryPosted::fromPayload(new JournalEntryPosted($reversal)->toPayload())->entry->reverses,
        );
    }

    /**
     * A refusal raised by an `apply*` method rather than a command: this history
     * cannot be reduced to a coherent state at all.
     */
    #[Test]
    public function itRejectsAStreamThatReopensAnAccountCodeWithADifferentClassification(): void
    {
        self::scenario()
            ->given(
                new AccountOpened(new AccountReference(AccountType::Asset, 'receivable:acme')),
                new AccountOpened(new AccountReference(AccountType::Liability, 'receivable:acme')),
            )
            ->thenReplayFailsWith(InvariantViolationException::class, 'Ledger stream is corrupt');
    }

    #[Test]
    public function aStreamThatOpensTheSameAccountTwiceAlikeStillReplays(): void
    {
        self::scenario()
            ->given(new AccountOpened(Books::cash()), new AccountOpened(Books::cash()))
            ->when(static fn(Ledger $ledger) => $ledger->closePeriod(self::january()))
            ->then(new AccountingPeriodClosed(self::january()));
    }

    // --- Persistence -------------------------------------------------------

    #[Test]
    public function itPersistsAnEntryEndToEnd(): void
    {
        $repository = self::repository();
        $ledger = Ledger::open(LedgerId::fromString('ledger-1'));
        $transaction = Books::transfer('txn-1');

        $ledger->recordTransaction($transaction, Books::posted($transaction))->expect('open');
        $ledger
            ->recordEntry(JournalSource::fromEvent('acme.sale.agreed:sale-1'), Books::sale('acme.sale.agreed:sale-1'))
            ->expect('open');
        $repository->persist($ledger);

        $reconstituted = $repository->retrieve(LedgerId::fromString('ledger-1'));

        // cash + receivable opened, the fact, its entry, sales opened, the sale's entry.
        self::assertSame(6, $reconstituted->aggregateRootVersion());
    }

    /**
     * The guide tells callers to `retrieve()` for every posting, first one included,
     * because `open()` forgets what existing books hold.
     */
    #[Test]
    public function retrievingBooksThatWereNeverStoredGivesAnEmptyLedger(): void
    {
        $repository = self::repository();
        $id = LedgerId::fromString('ledger-new');

        $ledger = $repository->retrieve($id);
        self::assertSame(0, $ledger->aggregateRootVersion());

        $ledger->recordEntry(JournalSource::fromEvent('sale:1'), Books::sale('sale:1'))->expect('open');
        $repository->persist($ledger);

        $this->expectException(SourceAlreadyPosted::class);
        $this->expectExceptionMessage('source event:sale:1 has already been recorded');

        $repository
            ->retrieve($id)
            ->recordEntry(JournalSource::fromEvent('sale:1'), Books::sale('sale:1'))
            ->expect('open');
    }

    /**
     * @return EventSourcedAggregateRootRepository<Ledger>
     */
    private static function repository(): EventSourcedAggregateRootRepository
    {
        return new EventSourcedAggregateRootRepository(Ledger::class, new InMemoryMessageRepository());
    }
}
