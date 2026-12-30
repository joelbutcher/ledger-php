<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * An application's own type, stored by {@see AdjustableCodec}.
 */
final readonly class AdjustableType implements TransactionType
{
    public function wireName(): string
    {
        return 'x_adjustable';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }
}
