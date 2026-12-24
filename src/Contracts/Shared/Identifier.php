<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts\Shared;

use InvalidArgumentException;
use Psl\Str;

/**
 * A domain identifier backed by an opaque, non-empty UTF-8 string (typically a ULID).
 *
 * Bounded contexts declare their own identity types by extending this base, e.g.
 * `final readonly class InvoiceId extends Identifier {}`. Aggregate-root ids
 * extend {@see AggregateRootIdentifier} instead. Comparison is type-safe and
 * symmetric: two identifiers are equal only when they share an exact runtime
 * class and value.
 */
abstract readonly class Identifier
{
    /** @var non-empty-string */
    public string $value;

    final public function __construct(string $value)
    {
        if ($value === '') {
            throw new InvalidArgumentException('An identifier value cannot be empty.');
        }

        if (!Str\is_utf8($value)) {
            throw new InvalidArgumentException('An identifier value must be valid UTF-8, or it could not be stored.');
        }

        $this->value = $value;
    }

    final public static function fromString(string $value): static
    {
        return new static($value);
    }

    /**
     * @return non-empty-string
     */
    final public function toString(): string
    {
        return $this->value;
    }

    final public function equals(self $other): bool
    {
        return $other::class === $this::class && $other->value === $this->value;
    }
}
