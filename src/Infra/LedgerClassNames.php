<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Infra;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use InvalidArgumentException;
use JoelButcher\Ledger\Core\LedgerEventNames;
use JoelButcher\Ledger\Core\LedgerIdentifierNames;

/**
 * The one class-name inflector for everything the ledger writes into stored
 * messages, under a prefix you choose.
 *
 * Three kinds of class name reach an event store, and every one is a permanent
 * identifier:
 *
 * - **events**, as the event type (`{prefix}.ledger.journal_entry_posted`), from
 *   {@see LedgerEventNames};
 * - the **aggregate-root id type** (`{prefix}.ledger_id`), from
 *   {@see LedgerIdentifierNames};
 * - the **aggregate root** (`{prefix}.ledger`), from {@see LedgerAggregateRootNames}.
 *
 * Build the inflector once and pass the same instance everywhere a class is
 * named: to `DefaultHeadersDecorator`, to your message serializer and to the
 * ledger repository. Left out anywhere, EventSauce derives the name from the PHP
 * class instead, and stored data becomes keyed to namespaces that may later move.
 *
 * ```php
 * $inflector = LedgerClassNames::inflector('acme');
 * $serializer = new ConstructingMessageSerializer($inflector);
 * ```
 *
 * If you store other classes in the same event store, merge {@see map()} with
 * your own map, refusing any class or name that appears twice.
 */
final class LedgerClassNames
{
    /**
     * Every class the ledger stores, mapped to its permanent name. The three maps
     * cannot collide: each names different classes, and every name ends in a
     * different suffix.
     *
     * @return array<class-string, non-empty-string>
     *
     * @throws InvalidArgumentException when the prefix is not lowercase letters and underscores,
     *     starting with a letter (programmer error)
     */
    public static function map(string $prefix): array
    {
        return [
            ...LedgerEventNames::under($prefix),
            ...LedgerIdentifierNames::under($prefix),
            ...LedgerAggregateRootNames::under($prefix),
        ];
    }

    /**
     * @throws InvalidArgumentException when the prefix is not lowercase letters and underscores,
     *     starting with a letter (programmer error)
     */
    public static function inflector(string $prefix): ClassNameInflector
    {
        return new ExplicitlyMappedClassNameInflector(self::map($prefix));
    }
}
