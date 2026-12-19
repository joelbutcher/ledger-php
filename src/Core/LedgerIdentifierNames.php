<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use InvalidArgumentException;
use JoelButcher\Ledger\Contracts\LedgerId;
use Psl\Regex;

/**
 * The stored name of the ledger's aggregate-root id type, under a prefix you
 * choose: `{prefix}.ledger_id`.
 *
 * An EventSauce message serializer writes the id's type next to every
 * aggregate-root id, and reads it back to rebuild the id on replay. This is the
 * name it writes, so it is a storage identifier like an event name: pick the
 * prefix once and never change it.
 *
 * {@see \JoelButcher\Ledger\Contracts\TransactionId} has no entry: it is stored
 * only as its string value.
 */
final class LedgerIdentifierNames
{
    /** See {@see LedgerEventNames} for why this is anchored with `\z`. */
    private const string PREFIX_PATTERN = '/^[a-z][a-z_]*\z/';

    /**
     * @return array<class-string, non-empty-string>
     *
     * @throws InvalidArgumentException when the prefix is not lowercase letters and underscores,
     *     starting with a letter (programmer error)
     */
    public static function under(string $prefix): array
    {
        if (!Regex\matches($prefix, self::PREFIX_PATTERN)) {
            throw new InvalidArgumentException(
                "Stored name prefix \"{$prefix}\" must be lowercase letters and underscores, starting with a letter.",
            );
        }

        return [LedgerId::class => "{$prefix}.ledger_id"];
    }
}
