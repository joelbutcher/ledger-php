<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\RetiredTransfer;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;

#[CoversNothing]
final class RefusalOrderTest extends TestCase
{
    protected function setUp(): void
    {
        Books::register();
    }

    /** Books that hold a transaction of a type retired since, as replay leaves them. */
    #[Test]
    public function aRedeliveredTransactionOfARetiredTypeIsStillARepeat(): void
    {
        $id = LedgerId::fromString('books-1');
        $transfer = Books::transfer('txn-1', type: new RetiredTransfer());
        $entry = Books::posted($transfer);
        $ledgers = new EventSourcedLedgerRepository(
            new InMemoryMessageRepository(),
            LedgerClassNames::inflector('acme'),
        );
        $ledgers->persistEvents(
            $id,
            4,
            new AccountOpened(Books::cash()),
            new AccountOpened(Books::receivable()),
            new TransactionRecorded($transfer),
            new JournalEntryPosted($entry),
        );

        $this->expectException(SourceAlreadyPosted::class);

        $ledgers->retrieve($id)->recordTransaction($transfer, $entry)->expect('open');
    }

    #[Test]
    public function aClosedPeriodDoesNotHideAnAccountOfTheWrongType(): void
    {
        $ledger = Ledger::open(LedgerId::fromString('books-1'));
        $sale = Books::sale('sale:1');
        $ledger->recordEntry($sale->source, $sale)->expect('open');
        $ledger->closePeriod(new AccountingPeriod('2025', Instant::of(Books::AT + 60)));

        $source = JournalSource::fromEvent('sale:2');
        $misclassified = JournalEntry::of($source, Instant::of(Books::AT), new Vector([
            JournalLine::debit(new AccountReference(AccountType::Expense, 'receivable:acme'), Books::gbp('1.00')),
            JournalLine::credit(Books::sales(), Books::gbp('1.00')),
        ]));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('Account receivable:acme is already open as asset');

        $refusal = $ledger->recordEntry($source, $misclassified);

        self::fail('The ledger answered with a value: ' . ($refusal->isErr() ? 'Err(ClosedAccountingPeriod)' : 'Ok'));
    }
}
