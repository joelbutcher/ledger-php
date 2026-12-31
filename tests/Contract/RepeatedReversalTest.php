<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;
use JoelButcher\Ledger\Contracts\EntryAlreadyReversed;
use JoelButcher\Ledger\Contracts\EntryNotPosted;
use JoelButcher\Ledger\Contracts\EntryPartlyCorrected;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\LedgerNotReloaded;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Contracts\SourcePostedDifferently;
use JoelButcher\Ledger\Core\Corrections;
use JoelButcher\Ledger\Core\EntryFingerprint;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\LedgerPolicy;
use JoelButcher\Ledger\Core\SourceKey;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;

#[CoversClass(Ledger::class)]
#[CoversClass(LedgerPolicy::class)]
#[CoversClass(EntryFingerprint::class)]
#[CoversClass(EntryAlreadyReversed::class)]
#[CoversClass(EntryNotPosted::class)]
#[CoversClass(EntryPartlyCorrected::class)]
#[CoversClass(Corrections::class)]
#[CoversClass(SourceKey::class)]
#[CoversClass(LedgerNotReloaded::class)]
final class RepeatedReversalTest extends TestCase
{
    /** @var EventSourcedAggregateRootRepository<Ledger> */
    private EventSourcedAggregateRootRepository $ledgers;

    private InMemoryMessageRepository $messages;

    protected function setUp(): void
    {
        Books::register();
        $this->messages = new InMemoryMessageRepository();
        $this->ledgers = new EventSourcedAggregateRootRepository(Ledger::class, $this->messages);
    }

    #[Test]
    public function aReversalPostsTheMirrorImageAndNamesItsOriginal(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);

        $source = $this->reverse($sale, 'refund:1', Books::AT + 60);

        self::assertEquals(JournalSource::fromEvent('refund:1'), $source);
        self::assertEquals(
            [$sale, $sale->reversedAs(JournalSource::fromEvent('refund:1'), Instant::of(Books::AT + 60))],
            $this->storedEntries(),
        );
    }

    #[Test]
    public function aTransactionsEntryCanBeReversed(): void
    {
        $transfer = Books::transfer('txn-1');
        $ledger = $this->load();
        $ledger->recordTransaction($transfer, Books::posted($transfer))->expect('open');
        $this->ledgers->persist($ledger);

        $this->reverse(Books::posted($transfer), 'refund:1');

        self::assertEquals($transfer->id()->toString(), $this->storedEntries()[1]->reverses?->reference);
    }

    #[Test]
    public function anEntryCannotBeReversedAgainUnderAnotherSource(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);
        $this->reverse($sale, 'refund:1');

        try {
            $this->reverse($sale, 'cancellation:1');
            self::fail('The sale was reversed twice.');
        } catch (EntryAlreadyReversed $refusal) {
            self::assertSame(
                'The entry for source event:sale:1 is already reversed by event:refund:1.',
                $refusal->getMessage(),
            );
            self::assertEquals($sale->source, $refusal->source);
            self::assertEquals(JournalSource::fromEvent('refund:1'), $refusal->reversedBy);
        }

        self::assertCount(2, $this->storedEntries());
    }

    #[Test]
    public function aPartlyCorrectedEntryCannotBeReversedInFull(): void
    {
        $sale = Books::sale('sale:1', '100.00');
        $this->post($sale);
        $this->post(JournalEntry::of(
            JournalSource::fromEvent('discount:1'),
            Instant::of(Books::AT),
            new Vector([
                JournalLine::debit(Books::sales(), Books::gbp('30.00')),
                JournalLine::credit(Books::receivable(), Books::gbp('30.00')),
            ]),
            $sale->source,
        ));

        try {
            $this->reverse($sale, 'refund:1');
            self::fail('More than what was left of the sale was reversed.');
        } catch (EntryPartlyCorrected $refusal) {
            self::assertSame(
                'The entry for source event:sale:1 is corrected by event:discount:1, so it cannot be reversed in '
                . 'full as well.',
                $refusal->getMessage(),
            );
            self::assertEquals($sale->source, $refusal->source);
            self::assertEquals(JournalSource::fromEvent('discount:1'), $refusal->correctedBy);
        }

        // Undo the correction, and all of the sale stands again.
        $this->reverse($this->storedEntries()[1], 'discount:1:undone');
        $this->reverse($sale, 'refund:1');

        self::assertCount(4, $this->storedEntries());
    }

    /** Each step undoes the one before, so the sale stands after an even number of them. */
    #[Test]
    public function anEntryWhoseReversalWasUndoneCanBeReversedAgain(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);
        $this->reverse($sale, 'refund:1');
        $this->reverse($this->storedEntries()[1], 'refund:1:undone');
        $this->reverse($this->storedEntries()[2], 'refund:1:redone');

        try {
            $this->reverse($sale, 'cancellation:1');
            self::fail('The sale was reversed while its refund stood.');
        } catch (EntryAlreadyReversed $refusal) {
            self::assertEquals(JournalSource::fromEvent('refund:1'), $refusal->reversedBy);
        }

        $this->reverse($this->storedEntries()[3], 'refund:1:undone:2');
        $this->reverse($sale, 'cancellation:1');

        self::assertCount(6, $this->storedEntries());
    }

    #[Test]
    public function aFullReversalIsReportedEvenWhenAPartialCorrectionCameFirst(): void
    {
        $sale = Books::sale('sale:1', '100.00');
        $this->post($sale);
        $this->post(self::discount($sale));
        $this->post($sale->reversedAs(JournalSource::fromEvent('refund:1'), Instant::of(Books::AT)));

        $this->expectException(EntryAlreadyReversed::class);

        $this->reverse($sale, 'cancellation:1');
    }

    /** Its original came later, so it can't be known to undo it. The sale is still protected. */
    #[Test]
    public function aCorrectionPostedBeforeItsOriginalStillCounts(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale->reversedAs(JournalSource::fromEvent('refund:1'), Instant::of(Books::AT)));
        $this->post($sale);

        $this->expectException(EntryPartlyCorrected::class);

        $this->reverse($sale, 'cancellation:1');
    }

    #[Test]
    public function aPartialCorrectionOnTheSameObjectAsksForAReload(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);
        $ledger = $this->load();
        $discount = self::discount($sale);
        $ledger->recordEntry($discount->source, $discount)->expect('open');

        $this->expectException(LedgerNotReloaded::class);
        $this->expectExceptionMessage('Source event:discount:1 was recorded on this ledger object');

        $ledger->reverse($sale, JournalSource::fromEvent('refund:1'), Instant::of(Books::AT))->expect('open');
    }

    #[Test]
    public function aReversalCanItselfBeReversed(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);
        $this->reverse($sale, 'refund:1');

        $this->reverse($this->storedEntries()[1], 'refund:1:undone');

        self::assertEquals($sale->lines, $this->storedEntries()[2]->lines);
    }

    #[Test]
    public function anEntryThatWasNeverPostedCannotBeReversed(): void
    {
        $sale = Books::sale('sale:404');

        try {
            $this->reverse($sale, 'refund:1');
            self::fail('An entry the ledger never posted was reversed.');
        } catch (EntryNotPosted $refusal) {
            self::assertSame(
                'Source event:sale:404 has posted nothing in this ledger, so there is no entry to reverse.',
                $refusal->getMessage(),
            );
            self::assertEquals($sale->source, $refusal->source);
        }

        self::assertSame([], $this->storedEntries());
    }

    #[Test]
    public function anEntryThatMovesOtherMoneyThanWasPostedCannotBeReversed(): void
    {
        $this->post(Books::sale('sale:1', '100.00'));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'The entry to reverse is not the one that event:sale:1 posted: it moves other money, or reverses another '
            . 'entry. Pass the entry as it was posted.',
        );

        $this->reverse(Books::sale('sale:1', '10.00'), 'refund:1');
    }

    /** Whether the original was right is not asked again: the answer must stay "already posted". */
    #[Test]
    public function aRedeliveredReversalIsReportedAsARepeat(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);
        $this->reverse($sale, 'refund:1');

        $this->expectException(SourceAlreadyPosted::class);

        $this->reverse($sale, 'refund:1', Books::AT + 60);
    }

    #[Test]
    public function aReversalCannotTakeASourceThatPostedSomethingElse(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);
        $this->post(Books::sale('sale:2'));

        $this->expectException(SourcePostedDifferently::class);

        $this->reverse($sale, 'sale:2');
    }

    #[Test]
    public function anEntryRecordedOnTheSameObjectIsNotReversedUntilItIsReloaded(): void
    {
        $sale = Books::sale('sale:1');
        $ledger = $this->load();
        $ledger->recordEntry($sale->source, $sale)->expect('open');

        $this->expectException(LedgerNotReloaded::class);
        $this->expectExceptionMessage(
            'Source event:sale:1 was recorded on this ledger object, which cannot tell whether it was saved. '
            . 'Load the ledger again first.',
        );

        $ledger->reverse($sale, JournalSource::fromEvent('refund:1'), Instant::of(Books::AT))->expect('open');
    }

    /** The first reversal may not be saved, so the second must not be told the entry is reversed. */
    #[Test]
    public function aSecondReversalOnTheSameObjectAsksForAReload(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);
        $ledger = $this->load();
        $ledger->reverse($sale, JournalSource::fromEvent('refund:1'), Instant::of(Books::AT))->expect('open');

        $this->expectException(LedgerNotReloaded::class);
        $this->expectExceptionMessage('Source event:refund:1 was recorded on this ledger object');

        $ledger->reverse($sale, JournalSource::fromEvent('cancellation:1'), Instant::of(Books::AT))->expect('open');
    }

    #[Test]
    public function theSameReversalTwiceOnOneObjectIsNotReportedAsPosted(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);
        $ledger = $this->load();
        $source = JournalSource::fromEvent('refund:1');
        $ledger->reverse($sale, $source, Instant::of(Books::AT))->expect('open');

        $this->expectException(LedgerNotReloaded::class);

        $ledger->reverse($sale, $source, Instant::of(Books::AT))->expect('open');
    }

    #[Test]
    public function aReversalInAClosedPeriodIsRefusedAndCanBePostedLater(): void
    {
        $sale = Books::sale('sale:1');
        $this->post($sale);
        $ledger = $this->load();
        $ledger->closePeriod(new AccountingPeriod('2025', Instant::of(Books::AT + 60)));
        $this->ledgers->persist($ledger);
        $source = JournalSource::fromEvent('refund:1');

        $refusal = $this->load()->reverse($sale, $source, Instant::of(Books::AT))->expectErr('the period is closed');

        self::assertInstanceOf(ClosedAccountingPeriod::class, $refusal);
        self::assertTrue(
            $this
                ->load()
                ->reverse($sale, $source, Instant::of(Books::AT + 60))
                ->isOk(),
        );
    }

    private static function discount(JournalEntry $sale): JournalEntry
    {
        return JournalEntry::of(
            JournalSource::fromEvent('discount:1'),
            Instant::of(Books::AT),
            new Vector([
                JournalLine::debit(Books::sales(), Books::gbp('30.00')),
                JournalLine::credit(Books::receivable(), Books::gbp('30.00')),
            ]),
            $sale->source,
        );
    }

    private function load(): Ledger
    {
        return $this->ledgers->retrieve(LedgerId::fromString('books-1'));
    }

    private function post(JournalEntry $entry): void
    {
        $ledger = $this->load();
        $ledger->recordEntry($entry->source, $entry)->expect('open');
        $this->ledgers->persist($ledger);
    }

    /**
     * @param non-empty-string $reference
     */
    private function reverse(JournalEntry $original, string $reference, int $at = Books::AT): JournalSource
    {
        $ledger = $this->load();
        $source = $ledger->reverse($original, JournalSource::fromEvent($reference), Instant::of($at))->expect('open');
        $this->ledgers->persist($ledger);

        return $source;
    }

    /**
     * @return list<JournalEntry>
     */
    private function storedEntries(): array
    {
        $entries = [];

        foreach ($this->messages->retrieveAll(LedgerId::fromString('books-1')) as $message) {
            $event = $message->payload();

            if ($event instanceof JournalEntryPosted) {
                $entries[] = $event->entry;
            }
        }

        return $entries;
    }
}
