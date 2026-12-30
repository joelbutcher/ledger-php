<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use InvalidArgumentException;
use JoelButcher\Ledger\Core\Events\AccountingPeriodClosed;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use Psl\Regex;

/**
 * The stored name of each ledger event, under a prefix you choose.
 *
 * Every name is `{prefix}.ledger.{event}`. The ledger owns the template and you
 * own the prefix, so two applications (or a package built on the ledger) can each
 * keep their own namespace of stored names. The names are written with every
 * ledger event, so they are permanent: pick the prefix once and never change it.
 *
 * You rarely need this map on its own.
 * {@see \JoelButcher\Ledger\Infra\LedgerClassNames::inflector()} merges it with
 * the id and aggregate-root names into the one inflector a serializer needs.
 */
final class LedgerEventNames
{
    /**
     * Every event a ledger records, by the last part of its stored name. This is the
     * only list: {@see \JoelButcher\Ledger\Infra\Ledger} can record nothing else, because
     * the type of what it records is read from here.
     */
    public const array EVENTS = [
        'transaction_recorded' => TransactionRecorded::class,
        'account_opened' => AccountOpened::class,
        'journal_entry_posted' => JournalEntryPosted::class,
        'accounting_period_closed' => AccountingPeriodClosed::class,
    ];

    /**
     * Anchored with `\z`, not `$`: in PCRE `$` also matches before a final
     * newline, which would let a prefix carry one into every stored name.
     */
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

        $names = [];

        foreach (self::EVENTS as $event => $class) {
            $names[$class] = "{$prefix}.ledger.{$event}";
        }

        return $names;
    }
}
