<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Examples\Support;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * An application type someone forgot to prefix. Example 02 shows it refused.
 */
final readonly class DepositReleased implements TransactionType
{
    public function wireName(): string
    {
        return 'deposit_released';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }
}
