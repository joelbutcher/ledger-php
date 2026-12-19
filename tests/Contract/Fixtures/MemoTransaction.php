<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A richer fact than the ledger's own: it carries a memo, and each side of its
 * entry moves its amount plus a fee it also owes, which a codec of its own
 * stores.
 */
final readonly class MemoTransaction implements Transaction
{
    public function __construct(
        public TransactionId $id,
        public TransactionType $type,
        public Money $money,
        public string $memo,
        public Instant $occurredAt,
        public ?Money $fee = null,
    ) {}

    public function id(): TransactionId
    {
        return $this->id;
    }

    public function type(): TransactionType
    {
        return $this->type;
    }

    public function money(): Money
    {
        return $this->money;
    }

    public function occurredAt(): Instant
    {
        return $this->occurredAt;
    }

    public function amountPerSide(): Money
    {
        return $this->fee === null ? $this->money : $this->money->plus($this->fee);
    }
}
