<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Unit;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\PostedTransactionCodec;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransaction;
use JoelButcher\Ledger\Tests\Contract\Fixtures\MemoTransfer;
use JoelButcher\Ledger\Tests\Contract\Fixtures\TransferReversal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;
use Psl\Type\Exception\CoercionException;

#[CoversClass(PostedTransactionCodec::class)]
final class PostedTransactionCodecTest extends TestCase
{
    #[Test]
    public function itSupportsOnlyTheLedgersOwnFact(): void
    {
        $codec = new PostedTransactionCodec();

        self::assertTrue($codec->supports($this->transaction()));
        self::assertFalse($codec->supports($this->memo()));
    }

    #[Test]
    public function itWritesEveryFieldInItsFrozenOrderUnderTheWireNameItIsGiven(): void
    {
        self::assertSame(
            [
                'id' => 'txn-1',
                'type' => 'as_registered',
                'money' => ['amount' => '12.34', 'currency' => 'EUR'],
                'provenance' => ['type' => 'invoice', 'reference' => 'inv_1'],
                'occurred_at' => ['second' => 1_750_000_000, 'nano' => 5],
            ],
            new PostedTransactionCodec()->encode($this->transaction(), 'as_registered'),
        );
    }

    #[Test]
    public function itRefusesToWriteAFactItDoesNotSupport(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('PostedTransactionCodec stores only PostedTransaction facts.');

        new PostedTransactionCodec()->encode($this->memo(), 'x_memo_transfer');
    }

    #[Test]
    public function itReadsBackWhatItWroteWithTheTypeItIsHanded(): void
    {
        $codec = new PostedTransactionCodec();
        $type = new TransferReversal();

        $decoded = $codec->decode($codec->encode($this->transaction(), 'test_transfer_reversal'), $type);

        self::assertTrue($decoded->id->equals(TransactionId::fromString('txn-1')));
        self::assertSame($type, $decoded->type);
        self::assertTrue($decoded->money->isEqualTo(Money::of('12.34', 'EUR')));
        self::assertTrue($decoded->provenance->equals(new Provenance('invoice', 'inv_1')));
        self::assertTrue($decoded->occurredAt->isEqualTo(Instant::of(1_750_000_000, 5)));
    }

    #[Test]
    public function itRefusesAPayloadWithNoId(): void
    {
        $this->expectException(CoercionException::class);

        new PostedTransactionCodec()->decode([
            'type' => 'test_transfer',
            'money' => ['amount' => '12.34', 'currency' => 'EUR'],
            'provenance' => ['type' => 'invoice', 'reference' => 'inv_1'],
            'occurred_at' => ['second' => 1_750_000_000, 'nano' => 5],
        ], new TransferReversal());
    }

    private function transaction(): PostedTransaction
    {
        return new PostedTransaction(
            TransactionId::fromString('txn-1'),
            new TransferReversal(),
            Money::of('12.34', 'EUR'),
            new Provenance('invoice', 'inv_1'),
            Instant::of(1_750_000_000, 5),
        );
    }

    private function memo(): MemoTransaction
    {
        return new MemoTransaction(
            TransactionId::fromString('txn-1'),
            new MemoTransfer(),
            Money::of('1.00', 'GBP'),
            'memo',
            Instant::of(0),
        );
    }
}
