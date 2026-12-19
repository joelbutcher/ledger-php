<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Examples\Support;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A type an application declares for itself. Its name starts with `x_`, which
 * no package may use.
 */
final readonly class DepositHeld implements TransactionType
{
    public function wireName(): string
    {
        return 'x_deposit_held';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }
}
