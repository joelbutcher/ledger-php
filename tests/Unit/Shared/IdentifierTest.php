<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit\Shared;

use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\Shared\AggregateRootIdentifier;
use JoelButcher\Ledger\Contracts\Shared\Identifier;
use JoelButcher\Ledger\Contracts\TransactionId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(Identifier::class)]
#[CoversClass(AggregateRootIdentifier::class)]
#[CoversClass(TransactionId::class)]
#[CoversClass(LedgerId::class)]
final class IdentifierTest extends TestCase
{
    #[Test]
    public function itExposesItsValue(): void
    {
        self::assertSame(
            'abc',
            TransactionId::fromString('abc')->toString(),
            'The identifier should expose the string it was built from.',
        );
        self::assertSame('abc', new TransactionId('abc')->value);
    }

    #[Test]
    public function itIsEqualToTheSameTypeAndValue(): void
    {
        self::assertTrue(
            TransactionId::fromString('abc')->equals(TransactionId::fromString('abc')),
            'Identifiers of the same concrete type and value should be equal.',
        );
    }

    #[Test]
    public function itDiffersByValue(): void
    {
        self::assertFalse(
            TransactionId::fromString('abc')->equals(TransactionId::fromString('xyz')),
            'Identifiers with different values should not be equal.',
        );
    }

    #[Test]
    public function itDiffersByConcreteTypeEvenWithTheSameValue(): void
    {
        self::assertFalse(
            LedgerId::fromString('shared')->equals(TransactionId::fromString('shared')),
            'Identifiers of different concrete types must never be equal, even sharing a value.',
        );
    }

    #[Test]
    public function itIsSymmetricAcrossDifferentIdentifierTypes(): void
    {
        $ledger = LedgerId::fromString('shared');
        $transaction = TransactionId::fromString('shared');

        self::assertSame(
            $ledger->equals($transaction),
            $transaction->equals($ledger),
            'Identifier equality must answer the same in both directions.',
        );
    }

    #[Test]
    public function itRejectsAnEmptyValue(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('An identifier value cannot be empty.');

        TransactionId::fromString('');
    }

    #[Test]
    public function anAggregateRootIdentifierIsAnEventSauceAggregateRootId(): void
    {
        $id = LedgerId::fromString('ledger-1');

        self::assertSame('ledger-1', $id->toString());
        self::assertInstanceOf(LedgerId::class, LedgerId::fromString('ledger-1'));
    }

    #[Test]
    public function itRejectsAValueThatIsNotUtf8(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('An identifier value must be valid UTF-8, or it could not be stored.');

        TransactionId::fromString("caf\xe9");
    }

    #[Test]
    public function itAcceptsAValueInAnyScript(): void
    {
        self::assertSame('café', TransactionId::fromString('café')->value);
    }
}
