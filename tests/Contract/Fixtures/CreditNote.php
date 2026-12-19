<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A credit that relieves tax, possibly at more than one rate. Stored by {@see ReferencedCodec}, under the wire name the upstream
 * stream uses.
 */
final readonly class CreditNote implements TransactionType
{
    public function wireName(): string
    {
        return 'credit_note';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }
}
