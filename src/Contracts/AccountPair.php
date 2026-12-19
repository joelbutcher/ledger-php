<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

/**
 * Two accounts and the side each one is on, each for the whole amount of one
 * movement.
 *
 * A pair is usually declared once, in its forward orientation, by whatever
 * decides where a {@see TransactionType} posts. {@see Direction::orient()} then
 * turns the declared pair into the pair that actually posts: as declared for a
 * {@see Direction::Forward} type, and with the sides swapped for a
 * {@see Direction::Reverse} one. Read the sides of a *declared* pair as
 * "debited" and "credited" only after orienting it; a reverse type's declared
 * `debit` is the account it credits.
 *
 * Naming the sides keeps a type's direction readable where the type declares it,
 * and {@see reversed()} derives the opposite movement from the pair rather than
 * keeping a second copy of it that could drift.
 *
 * Nothing refuses a pair whose two sides resolve to the same account: a chart is
 * yours to define and may legitimately pool two roles, and the entry still
 * balances.
 */
final readonly class AccountPair
{
    public function __construct(
        public AccountReference $debit,
        public AccountReference $credit,
    ) {}

    /** The same two accounts with the sides swapped: the movement undone. */
    public function reversed(): self
    {
        return new self($this->credit, $this->debit);
    }
}
