<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Infra;

use Psl;
use Psl\Exception\InvariantViolationException;
use Psl\Regex;

/**
 * The stored name of the ledger aggregate root, under a prefix you choose:
 * `{prefix}.ledger`.
 *
 * EventSauce's `EventSourcedAggregateRootRepository` writes the aggregate type
 * into every message it records, in the `__aggregate_root_type` header. This is
 * the name it writes, so it is a storage identifier like an event name: pick the
 * prefix once and never change it.
 */
final class LedgerAggregateRootNames
{
    /** See {@see \JoelButcher\Ledger\Core\LedgerEventNames} for why this is anchored with `\z`. */
    private const string PREFIX_PATTERN = '/^[a-z][a-z_]*\z/';

    /**
     * @return array<class-string, non-empty-string>
     *
     * @throws InvariantViolationException when the prefix is not lowercase letters and underscores,
     *     starting with a letter (programmer error)
     */
    public static function under(string $prefix): array
    {
        Psl\invariant(
            Regex\matches($prefix, self::PREFIX_PATTERN),
            'Stored name prefix "%s" must be lowercase letters and underscores, starting with a letter.',
            $prefix,
        );

        return [Ledger::class => "{$prefix}.ledger"];
    }
}
