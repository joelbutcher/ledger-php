<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A second class under any wire name, so two classes can claim one name.
 */
final readonly class OtherNamedType implements TransactionType
{
    /**
     * @param non-empty-string $wireName
     */
    public function __construct(
        private string $wireName,
    ) {}

    public function wireName(): string
    {
        return $this->wireName;
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }
}
