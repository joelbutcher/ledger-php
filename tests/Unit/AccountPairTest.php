<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AccountPair::class)]
final class AccountPairTest extends TestCase
{
    #[Test]
    public function itNamesWhichAccountIsDebitedAndWhichCredited(): void
    {
        $debit = new AccountReference(AccountType::Asset, 'clearing:acme');
        $credit = new AccountReference(AccountType::Asset, 'receivable');

        $pair = new AccountPair($debit, $credit);

        self::assertSame($debit, $pair->debit);
        self::assertSame($credit, $pair->credit);
    }

    #[Test]
    public function reversingSwapsTheSidesAndLeavesTheOriginalUntouched(): void
    {
        $debit = new AccountReference(AccountType::Asset, 'clearing:acme');
        $credit = new AccountReference(AccountType::Asset, 'receivable');
        $pair = new AccountPair($debit, $credit);

        $reversed = $pair->reversed();

        self::assertSame($credit, $reversed->debit);
        self::assertSame($debit, $reversed->credit);
        self::assertSame($debit, $pair->debit, 'Reversing must not mutate the declared pair.');
    }

    #[Test]
    public function reversingTwiceRestoresTheDeclaredOrientation(): void
    {
        $pair = new AccountPair(
            new AccountReference(AccountType::Expense, 'fees:acme'),
            new AccountReference(AccountType::Asset, 'clearing:acme'),
        );

        $restored = $pair->reversed()->reversed();

        self::assertSame($pair->debit, $restored->debit);
        self::assertSame($pair->credit, $restored->credit);
    }
}
