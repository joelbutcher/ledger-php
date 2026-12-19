<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

/**
 * A set of {@see TransactionType}s that ship together, with the codec that
 * stores their facts and the wire names the set once used and never reuses.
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
     * @return non-empty-list<TransactionType>
     */
    public function types(): array;

    /**
     * Wire names this package once shipped and never reuses. Nothing may
     * register them again, from any package or application: a stored fact may
     * still carry one, and a new type under it would read that fact back as
     * something it never was.
     *
     * @return list<non-empty-string>
     */
    public function retired(): array;

    public function codec(): TransactionCodec;
}
