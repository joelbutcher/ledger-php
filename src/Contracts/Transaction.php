<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use Brick\DateTime\Instant;
use Brick\Money\Money;

/**
 * A confirmed money movement for the ledger to record: what it is
 * ({@see type()}), how much ({@see money()}) and when it happened
 * ({@see occurredAt()}).
 *
 * A transaction is a fact, not a request: build one once the money has moved,
 * build its balanced {@see JournalEntry}, and record both through
 * {@see LedgerAggregateRoot::recordTransaction()}.
 *
 * This is the whole of what the ledger needs from a fact. {@see PostedTransaction}
 * is the ledger's own implementation; a package that stores richer facts
 * implements this interface on its own class and registers a
 * {@see TransactionCodec} that writes and reads its stored shape.
 */
interface Transaction
{
    public function id(): TransactionId;

    public function type(): TransactionType;

    /** The amount the fact moved. Always strictly positive: the type says which way it runs. */
    public function money(): Money;

    public function occurredAt(): Instant;

    /**
     * What each side of this fact's journal entry must total. Usually
     * {@see money()}.
     *
     * The ledger checks that a transaction-backed entry moves exactly twice this
     * amount (once on each side) in the fact's currency. A fact whose posting
     * moves more than its own amount on each side, for example because it also
     * raises an amount owed to a third party, returns that larger total here.
     */
    public function amountPerSide(): Money;
}
