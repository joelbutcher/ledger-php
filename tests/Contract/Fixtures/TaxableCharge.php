<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A charge that raises tax. Stored by {@see ReferencedCodec}, under the wire name the upstream
 * stream uses.
 */
final readonly class TaxableCharge implements TransactionType
{
    public function wireName(): string
    {
        return 'additional_charge';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }
}
