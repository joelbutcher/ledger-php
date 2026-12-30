<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use InvalidArgumentException;
use Psl\Str;

/**
 * Builds a dimensioned account code (`{role}:{dimension}`), such as
 * `receivable:acme`, for a chart of accounts. An empty dimension throws
 * `InvalidArgumentException` rather than producing a malformed code like `cash:`.
 *
 * So does a role that contains a colon. The first colon of a code ends its role, so
 * a dimension may hold more of them, but if a role could too, `receivable` with
 * `eu:acme` and `receivable:eu` with `acme` would share one account.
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
     *
     * @throws InvalidArgumentException when the role contains a colon or the dimension is empty (programmer error)
     */
    public static function dimensioned(string $role, string $dimension): string
    {
        if (Str\contains($role, ':')) {
            throw new InvalidArgumentException(
                "The account role \"{$role}\" cannot contain a colon: the first one in a code ends the role.",
            );
        }

        if ($dimension === '') {
            throw new InvalidArgumentException("The {$role} account dimension cannot be empty.");
        }

        return "{$role}:{$dimension}";
    }
}
