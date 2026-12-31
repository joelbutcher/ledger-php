<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSide;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(JournalLine::class)]
#[CoversClass(JournalSide::class)]
final class JournalLineTest extends TestCase
{
    #[Test]
    public function aDebitExposesItsAccountAmountAndSide(): void
    {
        $account = new AccountReference(AccountType::Asset, 'receivable');
        $line = JournalLine::debit($account, Money::of('42.00', 'GBP'));

        self::assertSame($account, $line->account);
        self::assertSame(JournalSide::Debit, $line->side);
        self::assertTrue($line->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($line->isDebit());
        self::assertFalse($line->isCredit());
    }

    #[Test]
    public function aCreditExposesTheCreditSide(): void
    {
        $line = JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('42.00', 'GBP'));

        self::assertSame(JournalSide::Credit, $line->side);
        self::assertTrue($line->isCredit());
        self::assertFalse($line->isDebit());
    }

    #[Test]
    public function itRejectsAZeroAmount(): void
    {
        $this->expectException(InvariantViolationException::class);

        JournalLine::debit(new AccountReference(AccountType::Asset, 'bank:acme'), Money::zero('GBP'));
    }

    #[Test]
    public function itRejectsANegativeAmount(): void
    {
        $this->expectException(InvariantViolationException::class);

        JournalLine::credit(new AccountReference(AccountType::Asset, 'bank:acme'), Money::of('-1.00', 'GBP'));
    }
}
