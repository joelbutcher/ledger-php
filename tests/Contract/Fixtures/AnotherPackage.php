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
     * @param list<non-empty-string>  $retired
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

    /**
     * @return non-empty-list<TransactionType>
     */
    public function types(): array
    {
        /** @var non-empty-list<TransactionType> */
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
