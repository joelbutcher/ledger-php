<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A fee taken by whoever moved the money, with no tax. Stored by {@see ReferencedCodec}, under the wire name the upstream
 * stream uses.
 */
final readonly class ServiceFee implements TransactionType
{
    public function wireName(): string
    {
        return 'fee';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }
}
