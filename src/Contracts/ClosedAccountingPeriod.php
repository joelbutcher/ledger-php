<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

use Brick\DateTime\Instant;
use JoelButcher\Ledger\Contracts\Shared\InstantText;

/**
 * A posting was refused because it is dated behind the close boundary.
 *
 * This is the expected shape of a late fact, not a programmer error: a
 * notification for a movement dated in a month that has since been signed off
 * is routine, and so is a statement file that lands after the close. Nothing is
 * broken when it happens — which is why it is a value a caller must handle,
 * returned in a `Result` from {@see LedgerAggregateRoot::recordTransaction()},
 * {@see LedgerAggregateRoot::recordEntry()} and
 * {@see LedgerAggregateRoot::reverse()}, rather than an exception that
 * makes the handling invisible at the call site.
 *
 * The caller must **re-date the fact into an open period**, conventionally the
 * current one with a note, and post it there. It must not retry unchanged, and
 * it must not drop the fact: the money moved whatever the books say.
 * {@see $closedThrough} is exactly the information needed to choose that period,
 * which is the second reason this is a value and not a throw: an exception
 * carries a message, and a message has to be parsed to be acted on.
 *
 * Deliberately not a `Throwable`. An error value that could be thrown
 * invites `throw $refusal` at the first call site where handling is
 * inconvenient, and the whole point is that the type forces the decision.
 */
final readonly class ClosedAccountingPeriod
{
    public function __construct(
        public Instant $occurredAt,
        public Instant $closedThrough,
    ) {}

    /**
     * @return non-empty-string
     */
    public function message(): string
    {
        return (
            'The ledger is closed through '
            . InstantText::of($this->closedThrough)
            . ' and cannot accept an entry dated '
            . InstantText::of($this->occurredAt)
            . '.'
        );
    }
}
