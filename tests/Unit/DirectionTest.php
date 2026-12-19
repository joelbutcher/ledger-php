<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\Direction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Direction::class)]
final class DirectionTest extends TestCase
{
    #[Test]
    public function forwardPostsThePairAsDeclared(): void
    {
        $pair = $this->pair();

        self::assertSame($pair, Direction::Forward->orient($pair));
    }

    #[Test]
    public function reversePostsTheSameTwoAccountsWithTheSidesSwapped(): void
    {
        $oriented = Direction::Reverse->orient($this->pair());

        self::assertSame('clearing:acme', $oriented->debit->code);
        self::assertSame('fees:acme', $oriented->credit->code);
    }

    private function pair(): AccountPair
    {
        return new AccountPair(
            new AccountReference(AccountType::Expense, 'fees:acme'),
            new AccountReference(AccountType::Asset, 'clearing:acme'),
        );
    }
}
