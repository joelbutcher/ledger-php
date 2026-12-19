<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * Money moved from one account to another, in the direction declared.
 */
final readonly class Transfer implements TransactionType
{
    public function wireName(): string
    {
        return 'test_transfer';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }
}
