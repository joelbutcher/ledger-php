<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

/**
 * Which way a {@see TransactionType} moves money across its {@see AccountPair}.
 *
 * A transaction amount is strictly positive, so direction cannot ride on the
 * sign: it belongs to the type. That is what lets a movement be run back along
 * the same accounts: a type that undoes another declares the same pair and runs
 * it in reverse.
 *
 * A type's pair is declared once, in its forward orientation, and the type says
 * which way it runs. A reversed movement is therefore the same pair with the
 * sides swapped rather than a second, hand-swapped copy of the pair that could
 * drift from the first.
 *
 * That is a convention a type keeps, not one the type system enforces: nothing
 * stops a Reverse type declaring a pair that is already swapped, which would post
 * it forwards. Test a type by the sides it actually posts.
 *
 * Not a wire identifier: it is never serialized. The type's wire name already
 * determines its direction.
 */
enum Direction
{
    /** The pair as declared: its debit account is debited and its credit account credited. */
    case Forward;

    /** The declared pair undone: the same two accounts, sides swapped. */
    case Reverse;

    /**
     * The pair this direction actually posts: the declared pair as-is, or with its
     * sides swapped.
     *
     * Orient a type's pair by that type's own direction. Orienting one type's pair
     * by another type's direction posts it the wrong way round.
     */
    public function orient(AccountPair $pair): AccountPair
    {
        return match ($this) {
            self::Forward => $pair,
            self::Reverse => $pair->reversed(),
        };
    }
}
