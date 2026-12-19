<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

/**
 * A type under any wire name, for asking the registry what it does with a name
 * no fixture package declares, or with one it does under another class.
 */
final readonly class NamedType implements TransactionType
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
        return Direction::Forward;
    }
}
