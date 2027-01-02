<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Infra;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use JoelButcher\Ledger\Core\LedgerEventNames;
use JoelButcher\Ledger\Core\LedgerIdentifierNames;
use Psl;
use Psl\Dict;
use Psl\Exception\InvariantViolationException;
use Psl\Iter;
use Psl\Str;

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
 * named: to your message serializer and to {@see EventSourcedLedgerRepository},
 * which checks it. Left out of EventSauce's own classes, they derive the name from
 * the PHP class instead, and stored data becomes keyed to namespaces that may later
 * move.
 *
 * ```php
 * $inflector = LedgerClassNames::inflector('acme');
 * $serializer = new ConstructingMessageSerializer($inflector, new ConstructingPayloadSerializer());
 * $ledgers = new EventSourcedLedgerRepository($messageRepository, $inflector);
 * ```
 *
 * If you store other classes in the same event store, pass their names as the
 * second argument of {@see inflector()}.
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
     * @throws InvariantViolationException when the prefix is not lowercase letters and underscores,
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
     * @param array<class-string, non-empty-string|non-empty-list<non-empty-string>> $alongside the names of
     *     other classes in the same event store. A class with a list of names is written under the first and
     *     read under all of them
     *
     * @throws InvariantViolationException when the prefix is not lowercase letters and underscores,
     *     starting with a letter, or when a class or a name appears twice (programmer error)
     */
    public static function inflector(string $prefix, array $alongside = []): ClassNameInflector
    {
        $map = self::map($prefix);
        $classes = Dict\flip($map);

        foreach ($alongside as $class => $names) {
            Psl\invariant(
                !Iter\contains_key($map, $class),
                '%s already has a stored name, given by the ledger.',
                $class,
            );

            foreach (\is_string($names) ? [$names] : $names as $name) {
                if (Iter\contains_key($classes, $name)) {
                    Psl\invariant_violation(
                        'The stored name "%s" is given to both %s and %s.',
                        $name,
                        $classes[$name],
                        $class,
                    );
                }

                $classes[$name] = $class;
            }
        }

        return new ExplicitlyMappedClassNameInflector([...$map, ...$alongside]);
    }

    /**
     * Checks that an inflector gives every ledger class its ledger name, all under one
     * prefix, and reads each name back as the same class.
     *
     * {@see EventSourcedLedgerRepository} calls this when it is built. Call it from a
     * test as well if you build the inflector from a map of your own: it fails when a
     * new version of the ledger adds a class that your map lacks.
     *
     * @throws InvariantViolationException when a ledger class has another name, or its name reads back as another class
     */
    public static function assertNamedBy(ClassNameInflector $inflector): void
    {
        $root = $inflector->classNameToType(Ledger::class);

        try {
            $names = self::map(Str\strip_suffix($root, '.ledger'));
        } catch (InvariantViolationException $exception) {
            throw self::misnamed(Ledger::class, $root, $exception);
        }

        foreach ($names as $class => $name) {
            $actual = $inflector->classNameToType($class);

            if ($actual !== $name) {
                throw self::misnamed($class, $actual);
            }

            $readBack = $inflector->typeToClassName($name);

            Psl\invariant(
                $readBack === $class,
                'The inflector reads "%s" back as %s, but it is the stored name of %s.',
                $name,
                $readBack,
                $class,
            );
        }
    }

    private static function misnamed(
        string $class,
        string $name,
        ?InvariantViolationException $previous = null,
    ): InvariantViolationException {
        return new InvariantViolationException(
            "The inflector names {$class} \"{$name}\", which is not its ledger name. Use "
            . 'LedgerClassNames::inflector(), and pass it the names of your own classes.',
            previous: $previous,
        );
    }
}
