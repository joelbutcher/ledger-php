<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;

/** A fact of an application's own, whose amount can still change. */
final class AdjustableTransaction implements Transaction
{
    public function __construct(
        public Money $money,
    ) {}

    public function id(): TransactionId
    {
        return TransactionId::fromString('txn-1');
    }

    public function type(): TransactionType
    {
        return new AdjustableType();
    }

    public function money(): Money
    {
        return $this->money;
    }

    public function occurredAt(): Instant
    {
        return Instant::of(Books::AT);
    }

    public function amountPerSide(): Money
    {
        return $this->money->abs();
    }
}
