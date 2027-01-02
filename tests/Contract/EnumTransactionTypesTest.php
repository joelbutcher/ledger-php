<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract;

use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use JoelButcher\Ledger\Core\PostedTransactionCodec;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Tests\Contract\Fixtures\IndistinctPayment;
use JoelButcher\Ledger\Tests\Contract\Fixtures\LeasePayment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

/**
 * The cases of an enum share one class, so telling types apart by class alone refused
 * the second case as the first one registered twice.
 */
#[CoversClass(TransactionTypeRegistry::class)]
final class EnumTransactionTypesTest extends TestCase
{
    #[Test]
    public function everyCaseOfAnEnumCanBeATransactionType(): void
    {
        $registry = self::registry();

        foreach (LeasePayment::cases() as $type) {
            self::assertSame($type, $registry->named($type->value));
            self::assertSame($type->value, $registry->wireNameOf($type));
        }
    }

    #[Test]
    public function registeringTheSameCasesAgainChangesNothing(): void
    {
        $once = self::registry();

        self::assertEquals($once, $once->withApplication(new PostedTransactionCodec(), ...LeasePayment::cases()));
    }

    #[Test]
    public function oneCaseListedTwiceIsRefusedByItsName(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . LeasePayment::class
            . '::Refund is listed more than once in the registration by application.',
        );

        TransactionTypeRegistry::empty()->withApplication(
            new PostedTransactionCodec(),
            LeasePayment::Refund,
            LeasePayment::Charge,
            LeasePayment::Refund,
        );
    }

    #[Test]
    public function twoCasesCannotShareAName(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type wire name "x_payment" is claimed by both '
            . IndistinctPayment::class
            . '::Charge (application) and '
            . IndistinctPayment::class
            . '::Refund (application).',
        );

        TransactionTypeRegistry::empty()->withApplication(new PostedTransactionCodec(), ...IndistinctPayment::cases());
    }

    /** The refund would be stored under the charge's name, and replay as a charge. */
    #[Test]
    public function aCaseCannotBeRecordedUnderTheNameOfAnother(): void
    {
        $registry = TransactionTypeRegistry::empty()->withApplication(
            new PostedTransactionCodec(),
            IndistinctPayment::Charge,
        );

        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . IndistinctPayment::class
            . '::Refund cannot be recorded: its wire name "x_payment" is registered to '
            . IndistinctPayment::class
            . '::Charge, so the fact would replay as that type.',
        );

        $registry->wireNameOf(IndistinctPayment::Refund);
    }

    private static function registry(): TransactionTypeRegistry
    {
        return TransactionTypeRegistry::empty()->withApplication(
            new PostedTransactionCodec(),
            ...LeasePayment::cases(),
        );
    }
}
