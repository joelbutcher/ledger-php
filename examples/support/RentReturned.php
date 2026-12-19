<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Examples\Support;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * Rent given back to a tenant: the reverse of {@see RentCharged}.
 */
final readonly class RentReturned implements TransactionType
{
    public function wireName(): string
    {
        return 'rent_returned';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }
}
