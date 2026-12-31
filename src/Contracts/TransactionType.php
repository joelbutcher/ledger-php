<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

/**
 * What a {@see Transaction} records, as an object that declares its own wire
 * name and direction, so behaviour is *asked* of the type rather than implied by
 * a name that code elsewhere `match`es on.
 *
 * The ledger ships no types. A package registers its types together with
 * {@see TransactionTypePackage}, and an application registers its own with
 * {@see \JoelButcher\Ledger\Core\TransactionTypeRegistry::registerApplication()},
 * under wire names starting with `x_`. A package that needs more from its types
 * (which accounts they post to, say) extends this interface.
 *
 * A type is stateless: two instances of one class are the same type. The cases of an
 * enum are different types, so a backed enum can list them all.
 */
interface TransactionType
{
    /**
     * The type's stable serialized name, e.g. `transfer`. A permanent wire
     * identifier: it is stored in every transaction fact ever recorded, and
     * replay resolves it back to the type. Renaming the class must never change
     * it; a type that means something new gets a new name.
     *
     * @return non-empty-string lower_snake_case
     */
    public function wireName(): string;

    /** Which way this type moves money across the account pair it posts to. */
    public function direction(): Direction;
}
