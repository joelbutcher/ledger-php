<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use Brick\Money\Context\CashContext;
use Brick\Money\Context\CustomContext;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\LedgerPolicy;
use JoelButcher\Ledger\Core\LedgerPostingRules;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Transfer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;

/**
 * An amount rounded for cash, or held to extra decimal places, used to escape as an
 * exception of Brick's own, which a caller that handles the ledger's refusals misses.
 */
#[CoversClass(Ledger::class)]
#[CoversClass(LedgerPolicy::class)]
#[CoversClass(LedgerPostingRules::class)]
final class UnusualMoneyIsRefusedByTheLedgerTest extends TestCase
{
    #[Test]
    #[DataProvider('amounts')]
    public function anEntryInACustomContextIsRefusedByName(Money $amount, string $named): void
    {
        $source = JournalSource::fromEvent('sale:1');
        $ledger = Ledger::open(LedgerId::fromString('books-1'));

        self::assertRefuses(
            $ledger,
            $named,
            static fn() => $ledger->recordEntry($source, self::entry($source, $amount))->expect('open'),
        );
    }

    #[Test]
    #[DataProvider('amounts')]
    public function aTransactionInACustomContextIsRefusedByName(Money $amount, string $named): void
    {
        Books::register();
        $ledger = Ledger::open(LedgerId::fromString('books-1'));
        $transaction = new PostedTransaction(
            TransactionId::fromString('txn-1'),
            new Transfer(),
            $amount,
            new Provenance('invoice', 'inv-1'),
            Instant::of(Books::AT),
        );
        $entry = self::entry(JournalSource::fromTransaction($transaction->id), $amount);

        self::assertRefuses(
            $ledger,
            $named,
            static fn() => $ledger->recordTransaction($transaction, $entry)->expect('open'),
        );
    }

    /**
     * @return iterable<string, array{Money, string}>
     */
    public static function amounts(): iterable
    {
        yield 'francs rounded for cash' => [Money::of('10.05', 'CHF', new CashContext(5)), 'CHF 10.05'];
        yield 'pounds to three places' => [Money::of('10.000', 'GBP', new CustomContext(3)), 'GBP 10.000'];
    }

    private static function entry(JournalSource $source, Money $amount): JournalEntry
    {
        return JournalEntry::of($source, Instant::of(Books::AT), new Vector([
            JournalLine::debit(Books::cash(), $amount),
            JournalLine::credit(Books::sales(), $amount),
        ]));
    }

    /**
     * @param callable(): mixed $posting
     */
    private static function assertRefuses(Ledger $ledger, string $named, callable $posting): void
    {
        $refusal = null;

        try {
            $posting();
        } catch (InvariantViolationException $exception) {
            $refusal = $exception->getMessage();
        }

        self::assertSame(
            "The journal entry posts {$named} in a money context of its own, which is not stored. "
            . "Convert the amount to Brick's default context first.",
            $refusal,
        );
        self::assertSame([], $ledger->releaseEvents());
    }
}
