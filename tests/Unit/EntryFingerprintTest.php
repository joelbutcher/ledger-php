<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Core\EntryFingerprint;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Books;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Str\Byte;

#[CoversClass(EntryFingerprint::class)]
final class EntryFingerprintTest extends TestCase
{
    #[Test]
    public function theOrderOfTheLinesAndTheDateDoNotMatter(): void
    {
        [$debit, $credit] = self::lines();

        self::assertSame(
            EntryFingerprint::of(self::entry([$debit, $credit], at: 1_750_000_000)),
            EntryFingerprint::of(self::entry([$credit, $debit], at: 1_760_000_000)),
        );
    }

    /**
     * It is held in memory for every entry a ledger ever posted.
     */
    #[Test]
    public function itStaysShortHoweverLongTheEntry(): void
    {
        [$debit, $credit] = self::lines();

        self::assertSame(32, Byte\length(EntryFingerprint::of(self::entry([$debit, $credit]))));
        self::assertSame(32, Byte\length(EntryFingerprint::of(self::entry([$debit, $credit, $debit, $credit]))));
        self::assertSame(
            64,
            Byte\length(EntryFingerprint::of(self::entry([$debit, $credit], JournalSource::fromEvent('sale:0')))),
        );
    }

    /**
     * @param list<JournalLine> $lines
     */
    #[Test]
    #[DataProvider('differentMoney')]
    public function differentMoneyHasADifferentFingerprint(array $lines, ?JournalSource $reverses): void
    {
        self::assertNotSame(
            EntryFingerprint::of(self::entry(self::lines())),
            EntryFingerprint::of(self::entry($lines, $reverses)),
        );
    }

    /**
     * @return iterable<string, array{list<JournalLine>, ?JournalSource}>
     */
    public static function differentMoney(): iterable
    {
        [$debit, $credit] = self::lines();
        $gbp = Books::gbp('10.00');

        yield 'another amount' => [
            [
                JournalLine::debit(Books::cash(), Books::gbp('10.01')),
                JournalLine::credit(Books::sales(), Books::gbp('10.01')),
            ],
            null,
        ];
        yield 'another currency' => [
            [
                JournalLine::debit(Books::cash(), Money::of('10.00', 'EUR')),
                JournalLine::credit(Books::sales(), Money::of('10.00', 'EUR')),
            ],
            null,
        ];
        yield 'another account' => [[JournalLine::debit(Books::receivable(), $gbp), $credit], null];
        yield 'another account type' => [
            [JournalLine::debit(new AccountReference(AccountType::Expense, 'cash'), $gbp), $credit],
            null,
        ];
        yield 'the opposite sides' => [
            [JournalLine::credit(Books::cash(), $gbp), JournalLine::debit(Books::sales(), $gbp)],
            null,
        ];
        yield 'the same lines twice' => [[$debit, $credit, $debit, $credit], null];
        yield 'a reversal of another entry' => [[$debit, $credit], JournalSource::fromEvent('sale:0')];
    }

    /** The original's own link is kept apart from its lines, so a reversal can be compared with a reversal. */
    #[Test]
    public function onlyTheMirrorImageUndoesAnEntry(): void
    {
        [$debit, $credit] = self::lines();
        $sale = self::entry([$debit, $credit]);
        $refund = $sale->reversedAs(JournalSource::fromEvent('refund:1'), Instant::of(Books::AT));
        $again = $refund->reversedAs(JournalSource::fromEvent('refund:1:undone'), Instant::of(Books::AT));

        self::assertTrue(EntryFingerprint::undoes($refund, EntryFingerprint::of($sale)));
        self::assertTrue(EntryFingerprint::undoes($again, EntryFingerprint::of($refund)));
        self::assertFalse(EntryFingerprint::undoes($again, EntryFingerprint::of($sale)));
    }

    /**
     * @return array{JournalLine, JournalLine}
     */
    private static function lines(): array
    {
        return [
            JournalLine::debit(Books::cash(), Books::gbp('10.00')),
            JournalLine::credit(Books::sales(), Books::gbp('10.00')),
        ];
    }

    /**
     * @param list<JournalLine> $lines
     */
    private static function entry(array $lines, ?JournalSource $reverses = null, int $at = Books::AT): JournalEntry
    {
        return JournalEntry::of(JournalSource::fromEvent('sale:1'), Instant::of($at), new Vector($lines), $reverses);
    }
}
