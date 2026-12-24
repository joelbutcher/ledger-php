<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

/**
 * A set of {@see TransactionType}s that ship together, with the codec that
 * stores their facts and the types the set has retired.
 *
 * Register one with
 * {@see \JoelButcher\Ledger\Core\TransactionTypeRegistry::registerPackage()},
 * once, before anything records or replays a fact of its types. Registering the
 * same package again is harmless.
 *
 * Package wire names must not start with `x_`: that prefix belongs to
 * applications, so no name an application chooses can collide with one a
 * package ships now or adds later.
 */
interface TransactionTypePackage
{
    /**
     * Who ships the types, used in refusal messages, e.g. the Composer package
     * name.
     *
     * @return non-empty-string
     */
    public function name(): string;

    /**
     * The types that can be recorded. Empty once a package has retired them all.
     *
     * @return list<TransactionType>
     */
    public function types(): array;

    /**
     * Types this package once shipped and no longer lets anyone record. Move a
     * type here from {@see types()} rather than deleting it: ledgers that recorded
     * it still hold its facts, and replaying them needs the type and
     * {@see codec()}, which must go on reading them.
     *
     * Nothing may register a retired wire name again, from any package or
     * application: a new type under it would read a stored fact back as something
     * it never was.
     *
     * @return list<TransactionType>
     */
    public function retired(): array;

    public function codec(): TransactionCodec;
}
