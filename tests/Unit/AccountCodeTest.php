<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use JoelButcher\Ledger\Core\AccountCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(AccountCode::class)]
final class AccountCodeTest extends TestCase
{
    #[Test]
    public function itJoinsARoleToItsDimension(): void
    {
        self::assertSame('clearing:acme', AccountCode::dimensioned('clearing', 'acme'));
    }

    /** Both would otherwise be `receivable:eu:acme`, one account for two different things. */
    #[Test]
    public function twoDifferentPairsNeverShareACode(): void
    {
        self::assertSame('receivable:eu:acme', AccountCode::dimensioned('receivable', 'eu:acme'));

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'The account role "receivable:eu" cannot contain a colon: the first one in a code ends the role.',
        );

        AccountCode::dimensioned('receivable:eu', 'acme');
    }

    #[Test]
    public function itRejectsAnEmptyDimensionRatherThanProduceAMalformedCode(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('bank');

        AccountCode::dimensioned('bank', '');
    }
}
