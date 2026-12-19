<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * The richer fact the upstream stream holds: a reference from whoever moved the
 * money, and an optional tax breakdown. {@see ReferencedCodec} stores it in the
 * upstream shape.
 */
final readonly class ReferencedTransaction implements Transaction
{
    /**
     * @param non-empty-string $referenceSource who issued the external reference
     * @param list<TaxLine>    $taxes
     */
    public function __construct(
        public TransactionId $id,
        public TransactionType $type,
        public Money $money,
        public string $referenceSource,
        public string $referenceType,
        public string $referenceId,
        public Provenance $provenance,
        public Instant $occurredAt,
        public array $taxes = [],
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

    /** The tax is inside the amount, so each side moves the amount itself. */
    public function amountPerSide(): Money
    {
        return $this->money;
    }
}
