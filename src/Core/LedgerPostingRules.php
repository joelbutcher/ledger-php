<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Core;

use Brick\DateTime\Instant;
use Brick\Math\BigDecimal;
use Brick\Money\Context\DefaultContext;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\Shared\InstantText;
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Core\Shared\PayloadValues;
use LogicException;
use Psl\Str;

/**
 * Consistency checks between a journal entry and what it claims to post.
 *
 * A transaction-backed entry must post exactly its transaction's source,
 * timestamp, currency and per-side total ({@see Transaction::amountPerSide()}).
 * A balanced entry that contradicts its transaction is refused. An event-backed
 * entry must carry a non-transaction source matching the one supplied. Your
 * posting policy builds the entry, so a mismatch is programmer error and throws
 * `LogicException`.
 *
 * @internal
 */
final class LedgerPostingRules
{
    public static function assertPostsTransaction(Transaction $transaction, JournalEntry $entry): void
    {
        if (!$entry->source->equals(JournalSource::fromTransaction($transaction->id()))) {
            throw new LogicException('The journal entry does not belong to the transaction being recorded.');
        }

        if (!$entry->occurredAt->isEqualTo($transaction->occurredAt())) {
            throw new LogicException('The journal entry timestamp does not match the transaction.');
        }

        $currency = $transaction->money()->getCurrency()->getCurrencyCode();
        $moved = BigDecimal::zero();

        foreach ($entry->lines as $line) {
            if ($line->amount->getCurrency()->getCurrencyCode() !== $currency) {
                throw new LogicException('The journal entry posts a currency other than the transaction currency.');
            }

            $moved = $moved->plus($line->amount->getAmount());
        }

        // JournalEntry::of() refuses an entry that does not balance per currency, and the loop
        // above admits only the transaction's currency, so the debit side and the credit side
        // each carry exactly half of what the entry moves. That half is what the fact posts.
        // Summing one side instead would read as a choice — debits, say — when no entry that
        // reaches here could tell the two apart.
        $perSide = $transaction->amountPerSide();

        if (
            $perSide->getCurrency()->getCurrencyCode() !== $currency
            || !$moved->isEqualTo($perSide->getAmount()->multipliedBy(2))
        ) {
            throw new LogicException('The journal entry total does not match the transaction amount.');
        }
    }

    /**
     * {@see Transaction} is an interface, so a class of your own may report an amount
     * that {@see \JoelButcher\Ledger\Contracts\PostedTransaction} would refuse. The
     * type says which way the money runs, so a negative amount would say it twice, and
     * a projection built on the fact would disagree with the books.
     */
    public static function assertMovesMoney(Transaction $transaction): void
    {
        if (!$transaction->money()->isPositive()) {
            throw new LogicException(
                "The transaction's amount is {$transaction->money()}, and it must be strictly positive: its type "
                . 'says which way the money runs.',
            );
        }
    }

    /**
     * Every amount must read back from storage as it was written, or the entry
     * would be recorded and the ledger could never be loaded again; see
     * {@see PayloadValues::readsBack()}.
     *
     * Only the amount and currency are stored, so it must also be in Brick's default
     * context. One rounded for cash would be recorded in that context and replayed in
     * the default one, and Brick refuses to add the two together.
     */
    public static function assertAmountsReadBack(JournalEntry $entry): void
    {
        foreach ($entry->lines as $line) {
            if (!$line->amount->getContext() instanceof DefaultContext) {
                throw new LogicException(
                    "The journal entry posts {$line->amount} in a money context of its own, which is not stored. "
                    . "Convert the amount to Brick's default context first.",
                );
            }

            if (!PayloadValues::readsBack($line->amount)) {
                throw new LogicException(
                    "The journal entry posts {$line->amount}, which would not read back from storage as the same "
                    . 'amount. Use the ISO currency at its standard number of decimals.',
                );
            }
        }
    }

    /**
     * The refusal a posting earns for being dated behind the close boundary, or
     * null when the period is open to it.
     *
     * A closed period is closed to everything, however the entry arrived — a late
     * webhook, a manual correction, a reversing journal. A ledger that let one
     * posting slip in after the books were signed off is a ledger whose
     * signed-off numbers are not reproducible, which is the whole reason for
     * closing.
     *
     * Correcting something that belongs to a closed period is done by posting the
     * correction in an OPEN one — see {@see JournalEntry::reversedAs()}.
     *
     * Returns the refusal rather than throwing it: a late fact is expected, and
     * {@see ClosedAccountingPeriod} explains why that makes it a value. The
     * nullable return is what lets the caller branch with `$closedThrough`
     * narrowed — the aggregate holds it as `?Instant`, and the refusal needs it
     * non-null.
     */
    public static function periodRefusal(Instant $occurredAt, ?Instant $closedThrough): ?ClosedAccountingPeriod
    {
        if ($closedThrough === null || !$occurredAt->isBefore($closedThrough)) {
            return null;
        }

        return new ClosedAccountingPeriod($occurredAt, $closedThrough);
    }

    /**
     * Closes run forward and never repeat. Silently accepting a re-close would
     * let a second close "confirm" a period whose books someone has since changed
     * their mind about, and leave two conflicting close facts in the stream with
     * nothing to choose between them.
     *
     * This throws rather than returning a value, unlike {@see periodRefusal()}:
     * nothing arrives late here. Closing is an administrative command someone
     * issues on purpose, so issuing it twice is a mistake in the caller —
     * programmer error, like every other guard in this class.
     */
    public static function assertCloseMovesForward(AccountingPeriod $period, ?Instant $closedThrough): void
    {
        if ($closedThrough !== null && !$period->closesAt->isAfter($closedThrough)) {
            throw new LogicException(Str\format(
                'The ledger is already closed through %s; a close must move forward.',
                InstantText::of($closedThrough),
            ));
        }
    }

    public static function assertBacksEventSource(JournalSource $source, JournalEntry $entry): void
    {
        if ($source->isTransaction()) {
            throw new LogicException('Transaction-backed entries must be recorded through recordTransaction().');
        }

        if (!$entry->source->equals($source)) {
            throw new LogicException('The journal entry does not belong to the supplied source.');
        }
    }
}
