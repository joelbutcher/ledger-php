<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A {@see Transfer} run back along the same two accounts.
 */
final readonly class TransferReversal implements TransactionType
{
    public function wireName(): string
    {
        return 'test_transfer_reversal';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }
}
