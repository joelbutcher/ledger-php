<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\LedgerNotReloaded;
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;
use JoelButcher\Ledger\Contracts\SourcePostedDifferently;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\VersionCheckingMessageRepository;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(Ledger::class)]
final class SourceAlreadyPostedMeansStoredTest extends TestCase
{
    protected function setUp(): void
    {
        Books::register();
    }

    #[Test]
    public function aPostingWhoseSaveFailedIsNotReportedAsAlreadyPosted(): void
    {
        $ledgers = new EventSourcedAggregateRootRepository(Ledger::class, new VersionCheckingMessageRepository());
        $id = LedgerId::fromString('books-1');
        $mine = $ledgers->retrieve($id);
        $theirs = $ledgers->retrieve($id);

        $other = Books::sale('sale:1');
        $theirs->recordEntry($other->source, $other)->expect('open');
        $ledgers->persist($theirs);

        $sale = Books::sale('sale:2');
        $mine->recordEntry($sale->source, $sale)->expect('open');

        try {
            $ledgers->persist($mine);
            self::fail('Expected a version conflict.');
        } catch (RuntimeException $conflict) {
            self::assertSame('Version conflict on books-1@1.', $conflict->getMessage());
        }

        $refusal = null;

        try {
            $mine->recordEntry($sale->source, $sale)->expect('open');
        } catch (LogicException $exception) {
            $refusal = $exception;
        }

        self::assertTrue(
            $ledgers->retrieve($id)->recordEntry($sale->source, $sale)->isOk(),
            'A freshly loaded ledger accepts sale:2, so it was never in the books.',
        );
        self::assertInstanceOf(LedgerNotReloaded::class, $refusal);
    }

    #[Test]
    public function aTransactionRecordedTwiceOnOneObjectAsksForAReload(): void
    {
        $transfer = Books::transfer('txn-1');
        $ledger = Ledger::open(LedgerId::fromString('books-1'));
        $ledger->recordTransaction($transfer, Books::posted($transfer))->expect('open');

        $this->expectException(LedgerNotReloaded::class);

        $ledger->recordTransaction($transfer, Books::posted($transfer))->expect('open');
    }

    #[Test]
    public function aRedeliveryWithALaterDateIsStillARepeat(): void
    {
        $ledgers = new EventSourcedAggregateRootRepository(Ledger::class, new VersionCheckingMessageRepository());
        $id = LedgerId::fromString('books-1');
        $ledger = $ledgers->retrieve($id);
        $sale = Books::sale('sale:1');
        $ledger->recordEntry($sale->source, $sale)->expect('open');
        $ledgers->persist($ledger);

        $redelivered = Books::sale('sale:1', at: Books::AT + 60);

        $this->expectException(SourceAlreadyPosted::class);

        $ledgers->retrieve($id)->recordEntry($redelivered->source, $redelivered)->expect('open');
    }

    #[Test]
    public function aDifferentAmountUnderAPostedSourceIsNotReportedAsAlreadyPosted(): void
    {
        $ledgers = new EventSourcedAggregateRootRepository(Ledger::class, new VersionCheckingMessageRepository());
        $id = LedgerId::fromString('books-1');
        $ledger = $ledgers->retrieve($id);
        $sale = Books::sale('sale:1', '10.00');
        $ledger->recordEntry($sale->source, $sale)->expect('open');
        $ledgers->persist($ledger);

        $different = Books::sale('sale:1', '999.00');
        $refusal = null;

        try {
            $ledgers->retrieve($id)->recordEntry($different->source, $different)->expect('open');
        } catch (LogicException $exception) {
            $refusal = $exception;
        }

        self::assertInstanceOf(SourcePostedDifferently::class, $refusal);
    }
}
