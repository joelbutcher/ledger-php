<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/** An application's types listed as one enum. */
enum LeasePayment: string implements TransactionType
{
    case Charge = 'x_lease_charge';
    case Refund = 'x_lease_refund';

    public function wireName(): string
    {
        return $this->value;
    }

    public function direction(): Direction
    {
        return $this === self::Charge ? Direction::Forward : Direction::Reverse;
    }
}
