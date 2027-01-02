<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\AdjustableCodec;
use JoelButcher\Ledger\Tests\Contract\Fixtures\AdjustableTransaction;
use JoelButcher\Ledger\Tests\Contract\Fixtures\AdjustableType;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\JsonRoundTripMessageRepository;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;

#[CoversNothing]
final class RecordedFactMatchesItsEntryTest extends TestCase
{
    protected function setUp(): void
    {
        TransactionTypeRegistry::registerApplication(new AdjustableCodec(), new AdjustableType());
    }

    #[Test]
    public function aFactChangedAfterRecordingIsStoredAsItWasRecorded(): void
    {
        $messages = new InMemoryMessageRepository();
        $ledgers = new EventSourcedLedgerRepository(
            new JsonRoundTripMessageRepository($messages),
            LedgerClassNames::inflector('acme'),
        );
        $id = LedgerId::fromString('books-1');
        $fact = new AdjustableTransaction(Books::gbp('10.00'));

        $ledger = $ledgers->retrieve($id);
        $ledger->recordTransaction($fact, self::entryFor($fact))->expect('open');
        $fact->money = Books::gbp('777.00');
        $ledgers->persist($ledger);

        $stored = [];

        foreach ($messages->retrieveAll($id) as $message) {
            $event = $message->payload();

            if ($event instanceof TransactionRecorded) {
                $stored[] = (string) $event->transaction->money();
            }
        }

        self::assertSame(['GBP 10.00'], $stored);
    }

    #[Test]
    public function aFactWithANegativeAmountIsRefused(): void
    {
        $fact = new AdjustableTransaction(Books::gbp('-10.00'));

        $this->expectException(InvariantViolationException::class);

        Ledger::open(LedgerId::fromString('books-1'))->recordTransaction($fact, self::entryFor($fact))->expect('open');
    }

    private static function entryFor(AdjustableTransaction $fact): JournalEntry
    {
        return JournalEntry::of(JournalSource::fromTransaction($fact->id()), $fact->occurredAt(), new Vector([
            JournalLine::debit(Books::cash(), $fact->amountPerSide()),
            JournalLine::credit(Books::receivable(), $fact->amountPerSide()),
        ]));
    }
}
