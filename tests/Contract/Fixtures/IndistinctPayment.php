<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/** An enum whose cases all claim one wire name, which is a mistake. */
enum IndistinctPayment implements TransactionType
{
    case Charge;
    case Refund;

    public function wireName(): string
    {
        return 'x_payment';
    }

    public function direction(): Direction
    {
        return $this === self::Charge ? Direction::Forward : Direction::Reverse;
    }
}
