<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Tests\Contract\Fixtures\Transfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\TransferReversal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(PostedTransaction::class)]
final class PostedTransactionTest extends TestCase
{
    #[Test]
    public function itAnswersTheLedgerContractFromItsFields(): void
    {
        $type = new Transfer();
        $transaction = new PostedTransaction(
            TransactionId::fromString('txn-1'),
            $type,
            Money::of('42.00', 'GBP'),
            new Provenance('invoice', 'inv_1'),
            Instant::of(1_750_000_000),
        );

        self::assertTrue($transaction->id()->equals(TransactionId::fromString('txn-1')));
        self::assertSame($type, $transaction->type());
        self::assertTrue($transaction->money()->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($transaction->occurredAt()->isEqualTo(Instant::of(1_750_000_000)));
        self::assertTrue($transaction->provenance->equals(new Provenance('invoice', 'inv_1')));
    }

    #[Test]
    public function eachSideOfItsEntryMovesExactlyItsAmount(): void
    {
        $transaction = $this->transaction('txn-1', '42.00');

        self::assertSame($transaction->money, $transaction->amountPerSide());
    }

    #[Test]
    public function itRejectsAZeroAmount(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('A transaction amount must be strictly positive.');

        $this->transaction('txn-1', '0.00');
    }

    #[Test]
    public function itRejectsANegativeAmount(): void
    {
        $this->expectException(InvariantViolationException::class);

        $this->transaction('txn-1', '-0.01');
    }

    #[Test]
    public function factsAreEqualByIdAlone(): void
    {
        $original = $this->transaction('txn-1', '42.00');

        self::assertTrue($original->equals(
            new PostedTransaction(
                TransactionId::fromString('txn-1'),
                new TransferReversal(),
                Money::of('1.00', 'EUR'),
                new Provenance('manual', 'other'),
                Instant::of(0),
            ),
        ));
        self::assertFalse($original->equals($this->transaction('txn-2', '42.00')));
    }

    /**
     * @param non-empty-string $id
     */
    private function transaction(string $id, string $amount): PostedTransaction
    {
        return new PostedTransaction(
            TransactionId::fromString($id),
            new Transfer(),
            Money::of($amount, 'GBP'),
            new Provenance('invoice', 'inv_1'),
            Instant::of(1_750_000_000),
        );
    }
}
