<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use InvalidArgumentException;
use Psl\Str;

/**
 * A fully-resolved reference to a ledger account: its stable {@see $code}
 * (e.g. `cash`, `receivable:acme`, `sales`) and its {@see AccountType}.
 *
 * Your chart of accounts produces references; a journal line carries one so
 * entries are self-describing without a second lookup. Equality is by exact
 * type and code.
 */
final readonly class AccountReference
{
    /** @var non-empty-string */
    public string $code;

    public function __construct(
        public AccountType $type,
        string $code,
    ) {
        if ($code === '') {
            throw new InvalidArgumentException('An account code cannot be empty.');
        }

        if (!Str\is_utf8($code)) {
            throw new InvalidArgumentException('An account code must be valid UTF-8, or it could not be stored.');
        }

        $this->code = $code;
    }

    public function equals(self $other): bool
    {
        return $other->type === $this->type && $other->code === $this->code;
    }
}
