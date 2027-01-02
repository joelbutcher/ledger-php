<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(AccountReference::class)]
final class AccountReferenceTest extends TestCase
{
    #[Test]
    public function itExposesItsCodeAndType(): void
    {
        $account = new AccountReference(AccountType::Asset, 'receivable');

        self::assertSame('receivable', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function itRejectsAnEmptyCode(): void
    {
        $this->expectException(InvariantViolationException::class);

        new AccountReference(AccountType::Asset, '');
    }

    #[Test]
    public function itIsEqualWhenTypeAndCodeMatch(): void
    {
        self::assertTrue(new AccountReference(AccountType::Asset, 'bank:acme')->equals(new AccountReference(
            AccountType::Asset,
            'bank:acme',
        )));
    }

    #[Test]
    public function itDiffersWhenTheCodeDiffers(): void
    {
        self::assertFalse(new AccountReference(AccountType::Asset, 'bank:acme')->equals(new AccountReference(
            AccountType::Asset,
            'bank:other',
        )));
    }

    #[Test]
    public function itDiffersWhenTheTypeDiffers(): void
    {
        self::assertFalse(new AccountReference(AccountType::Asset, 'revenue')->equals(new AccountReference(
            AccountType::Income,
            'revenue',
        )));
    }

    #[Test]
    public function itRejectsACodeThatIsNotUtf8(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('An account code must be valid UTF-8, or it could not be stored.');

        new AccountReference(AccountType::Asset, "receivable:caf\xe9");
    }

    #[Test]
    public function itAcceptsACodeInAnyScript(): void
    {
        self::assertSame('receivable:café', new AccountReference(AccountType::Asset, 'receivable:café')->code);
    }
}
