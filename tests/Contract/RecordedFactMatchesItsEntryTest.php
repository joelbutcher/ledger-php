<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Core\Shared\PayloadValues;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\JsonRoundTripMessageRepository;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Type;

/** A consumer's own fact, whose amount can still change. */
final class AdjustableTransaction implements Transaction
{
    public function __construct(
        public Money $money,
    ) {}

    public function id(): TransactionId
    {
        return TransactionId::fromString('txn-1');
    }

    public function type(): TransactionType
    {
        return new AdjustableType();
    }

    public function money(): Money
    {
        return $this->money;
    }

    public function occurredAt(): Instant
    {
        return Instant::of(Books::AT);
    }

    public function amountPerSide(): Money
    {
        return $this->money->abs();
    }
}

final readonly class AdjustableType implements TransactionType
{
    public function wireName(): string
    {
        return 'x_adjustable';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }
}

final readonly class AdjustableCodec implements TransactionCodec
{
    public function supports(Transaction $transaction): bool
    {
        return $transaction instanceof AdjustableTransaction;
    }

    public function encode(Transaction $transaction, string $wireName): array
    {
        return ['type' => $wireName, 'money' => PayloadValues::money($transaction->money())];
    }

    public function decode(array $payload, TransactionType $type): AdjustableTransaction
    {
        return new AdjustableTransaction(PayloadValues::moneyFrom($payload['money'] ?? null));
    }
}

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

        $this->expectException(LogicException::class);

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
