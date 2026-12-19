<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Examples\Support;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * Rent charged to a tenant: part of the example package {@see RentPackage}.
 */
final readonly class RentCharged implements TransactionType
{
    public function wireName(): string
    {
        return 'rent_charged';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }
}
