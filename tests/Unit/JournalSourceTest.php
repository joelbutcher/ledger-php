<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\JournalSourceType;
use JoelButcher\Ledger\Contracts\TransactionId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(JournalSource::class)]
#[CoversClass(JournalSourceType::class)]
final class JournalSourceTest extends TestCase
{
    #[Test]
    public function itPinsTheStableValueOfEachKind(): void
    {
        self::assertSame('transaction', JournalSourceType::Transaction->value);
        self::assertSame('event', JournalSourceType::Event->value);
    }

    #[Test]
    public function aTransactionSourceCarriesTheTransactionIdAsItsReference(): void
    {
        $source = JournalSource::fromTransaction(TransactionId::fromString('txn-1'));

        self::assertSame(JournalSourceType::Transaction, $source->type);
        self::assertSame('txn-1', $source->reference);
        self::assertTrue($source->isTransaction());
    }

    #[Test]
    public function anEventSourceCarriesAnOpaqueReference(): void
    {
        $source = JournalSource::fromEvent('acme.sale.agreed:sale-1');

        self::assertSame(JournalSourceType::Event, $source->type);
        self::assertSame('acme.sale.agreed:sale-1', $source->reference);
        self::assertFalse($source->isTransaction());
    }

    #[Test]
    public function itRejectsAnEmptyEventReference(): void
    {
        $this->expectException(InvariantViolationException::class);

        // Deliberately violates the non-empty-string contract to prove the runtime guard.
        JournalSource::fromEvent(''); // @phpstan-ignore argument.type
    }

    #[Test]
    public function sourcesAreEqualOnlyWhenTypeAndReferenceMatch(): void
    {
        $transaction = JournalSource::fromTransaction(TransactionId::fromString('x'));

        self::assertTrue($transaction->equals(JournalSource::fromTransaction(TransactionId::fromString('x'))));
        self::assertFalse($transaction->equals(JournalSource::fromEvent('x')), 'A different kind must differ.');
        self::assertFalse(
            $transaction->equals(JournalSource::fromTransaction(TransactionId::fromString('y'))),
            'A different reference must differ.',
        );
    }

    #[Test]
    public function itRejectsAReferenceThatIsNotUtf8(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('A journal source reference must be valid UTF-8, or it could not be stored.');

        JournalSource::fromEvent("sale:caf\xe9");
    }

    #[Test]
    public function itAcceptsAReferenceInAnyScript(): void
    {
        self::assertSame('sale:café', JournalSource::fromEvent('sale:café')->reference);
    }
}
