<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * The ledger's own {@see Transaction}: an id, a type, an amount, where it came
 * from and when.
 *
 * Use it when the ledger is all you need. Register your types with
 * {@see \JoelButcher\Ledger\Core\PostedTransactionCodec} and facts of this class
 * store as `{id, type, money, provenance, occurred_at}`.
 *
 * Each side of its journal entry moves exactly its amount
 * ({@see amountPerSide()}).
 */
final readonly class PostedTransaction implements Transaction
{
    /**
     * @throws InvalidArgumentException when the amount is not strictly positive (programmer error)
     */
    public function __construct(
        public TransactionId $id,
        public TransactionType $type,
        public Money $money,
        public Provenance $provenance,
        public Instant $occurredAt,
    ) {
        if (!$money->isPositive()) {
            throw new InvalidArgumentException('A transaction amount must be strictly positive.');
        }
    }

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
        return $this->money;
    }

    /**
     * Facts are identified by their id: two references to the same recorded fact
     * are equal regardless of any other field.
     */
    public function equals(self $other): bool
    {
        return $other->id->equals($this->id);
    }
}
