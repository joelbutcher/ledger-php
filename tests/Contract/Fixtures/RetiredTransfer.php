<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A type {@see FixturePackage} once let anyone record and has since retired.
 */
final readonly class RetiredTransfer implements TransactionType
{
    public function wireName(): string
    {
        return FixturePackage::RETIRED;
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }
}
