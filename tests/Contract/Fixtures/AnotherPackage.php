<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Tests\Contract\Fixtures;

use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Contracts\TransactionTypePackage;
use JoelButcher\Ledger\Core\PostedTransactionCodec;

/**
 * A package built from whatever a test hands it, for asking the registry what it
 * does when two packages meet.
 */
final readonly class AnotherPackage implements TransactionTypePackage
{
    /**
     * @param non-empty-string        $name
     * @param list<TransactionType>   $types
     * @param list<TransactionType>   $retired
     */
    public function __construct(
        private string $name,
        private array $types,
        private array $retired = [],
        private TransactionCodec $codec = new PostedTransactionCodec(),
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function types(): array
    {
        return $this->types;
    }

    public function retired(): array
    {
        return $this->retired;
    }

    public function codec(): TransactionCodec
    {
        return $this->codec;
    }
}
