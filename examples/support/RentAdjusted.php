<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Examples\Support;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A type {@see RentPackage} has retired: facts already stored under it are still
 * read, and example 02 shows a new one refused.
 */
final readonly class RentAdjusted implements TransactionType
{
    public function wireName(): string
    {
        return 'rent_adjusted';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }
}
