<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A transfer whose package stores it through {@see MisnamingCodec}, so every fact
 * of this type would be written under the wrong `type`.
 */
final readonly class MisnamedTransfer implements TransactionType
{
    public function wireName(): string
    {
        return 'test_misnamed_transfer';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }
}
