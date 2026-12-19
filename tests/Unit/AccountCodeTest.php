<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use InvalidArgumentException;
use JoelButcher\Ledger\Core\AccountCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AccountCode::class)]
final class AccountCodeTest extends TestCase
{
    #[Test]
    public function itJoinsARoleToItsDimension(): void
    {
        self::assertSame('clearing:acme', AccountCode::dimensioned('clearing', 'acme'));
    }

    #[Test]
    public function itRejectsAnEmptyDimensionRatherThanProduceAMalformedCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('bank');

        AccountCode::dimensioned('bank', '');
    }
}
