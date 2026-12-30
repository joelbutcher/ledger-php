<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use Brick\DateTime\Instant;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An entry dated in a closed period comes back as an `Err` with nothing recorded.
 * A caller that ignores it has lost the posting, so PHP must say so.
 *
 * The method is called by name because PHPStan rejects a result that is plainly
 * ignored, which is the other half of the same protection.
 *
 * @see https://github.com/joelbutcher/ledger-php/issues/1
 */
#[CoversClass(Ledger::class)]
final class IgnoredPostingRefusalTest extends TestCase
{
    protected function setUp(): void
    {
        Books::register();
    }

    /**
     * @param list<mixed> $arguments
     */
    #[Test]
    #[RequiresPhp('>= 8.5.0')]
    #[DataProvider('refusedPostings')]
    public function ignoringARefusedPostingWarns(string $method, array $arguments): void
    {
        $ledger = Ledger::open(LedgerId::fromString('books-1'));
        $ledger->closePeriod(new AccountingPeriod('2025-06', Instant::of(Books::AT + 1)));
        $ledger->releaseEvents();
        $warnings = [];

        set_error_handler(static function (int $_level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $ledger->{$method}(...$arguments);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $ledger->releaseEvents(), 'The posting was refused, so there is nothing to store.');
        self::assertCount(1, $warnings, 'Nothing told the caller that the posting was dropped.');
        self::assertStringContainsString('an Err means nothing was recorded', $warnings[0]);
    }

    /**
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function refusedPostings(): iterable
    {
        $reversal = self::correction();
        $transfer = Books::transfer('txn-1');

        yield 'a correction' => ['recordEntry', [$reversal->source, $reversal]];
        yield 'a transaction' => ['recordTransaction', [$transfer, Books::posted($transfer)]];
    }

    private static function correction(): JournalEntry
    {
        return Books::sale('sale:inv-1')->reversedAs(
            JournalSource::fromEvent('sale:inv-1:reversed'),
            Instant::of(Books::AT),
        );
    }
}
