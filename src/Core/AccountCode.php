<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use InvalidArgumentException;

/**
 * Builds a dimensioned account code (`{role}:{dimension}`), such as
 * `receivable:acme`, for a chart of accounts. An empty dimension throws
 * `InvalidArgumentException` rather than producing a malformed code like `cash:`.
 *
 * The format is a stored string: account codes are written into every journal
 * entry, so `{role}:{dimension}` never changes.
 */
final class AccountCode
{
    /**
     * @param non-empty-string $role
     *
     * @return non-empty-string
     */
    public static function dimensioned(string $role, string $dimension): string
    {
        if ($dimension === '') {
            throw new InvalidArgumentException("The {$role} account dimension cannot be empty.");
        }

        return "{$role}:{$dimension}";
    }
}
