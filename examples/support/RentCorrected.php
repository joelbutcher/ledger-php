<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Examples\Support;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A new type in another package that tries to reuse a retired name. Example 02
 * shows it refused.
 */
final readonly class RentCorrected implements TransactionType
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
