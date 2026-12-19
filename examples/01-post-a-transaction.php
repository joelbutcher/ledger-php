<?php

declare(strict_types=1);

/*
 * Example 1: post a transaction, close a period, and see what the ledger refuses.
 *
 * A transaction is a fact: money moved, of a known type, at a known time. The
 * ledger records it beside the journal entry that posts it, in one step, so the
 * books can never hold one without the other. The ledger does not decide which
 * accounts an entry uses: that is your posting rule. It only checks that the
 * entry balances, that its accounts keep their types, and that its date falls
 * after the last closed period.
 *
 *     php examples/01-post-a-transaction.php
 */

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\UnbalancedJournalEntry;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use JoelButcher\Ledger\Examples\Support\RentCharged;
use JoelButcher\Ledger\Examples\Support\RentPackage;
use JoelButcher\Ledger\Infra\Ledger;
use Psl\Collection\Vector;

use function JoelButcher\Ledger\Examples\Support\in_memory_ledgers;
use function JoelButcher\Ledger\Examples\Support\journal_rows;
use function JoelButcher\Ledger\Examples\Support\print_when_run_directly;
use function JoelButcher\Ledger\Examples\Support\stored_event_names;

require_once __DIR__ . '/support/bootstrap.php';

// At boot: every transaction type the ledger may store must be registered, so
// that the stream can be read back. Registering twice is harmless.
TransactionTypeRegistry::registerPackage(new RentPackage());

[$messages, $ledgers] = in_memory_ledgers();
$id = LedgerId::fromString('books-1');

// The chart is yours. Accounts are opened the first time an entry uses them.
$receivable = new AccountReference(AccountType::Asset, 'receivable:tenant_7');
$rent = new AccountReference(AccountType::Income, 'rent');

// 1. The fact, and the entry your posting rule makes of it.
$charge = new PostedTransaction(
    TransactionId::fromString('txn-1'),
    new RentCharged(),
    Money::of('950.00', 'GBP'),
    new Provenance('lease', 'lease-7'),
    Instant::of(1_767_571_200), // 2026-01-05
);
$entry = JournalEntry::of(JournalSource::fromTransaction($charge->id), $charge->occurredAt, new Vector([
    JournalLine::debit($receivable, $charge->money),
    JournalLine::credit($rent, $charge->money),
]));

$ledger = Ledger::open($id);
$ledger->recordTransaction($charge, $entry)->expect('the books are open in January');
$ledgers->persist($ledger);

// 2. Close January. Nothing dated before 1 February is accepted after this.
$ledger = $ledgers->retrieve($id);
$ledger->closePeriod(new AccountingPeriod('2026-01', Instant::of(1_769_904_000)));
$ledgers->persist($ledger);

// 3. A late charge for January is an everyday outcome, so it comes back as a value.
$late = new PostedTransaction(
    TransactionId::fromString('txn-2'),
    new RentCharged(),
    Money::of('40.00', 'GBP'),
    new Provenance('lease', 'lease-7'),
    Instant::of(1_768_435_200), // 2026-01-15
);
$refusal = $ledgers->retrieve($id)->recordTransaction($late, JournalEntry::of(
    JournalSource::fromTransaction($late->id),
    $late->occurredAt,
    new Vector([
        JournalLine::debit($receivable, $late->money),
        JournalLine::credit($rent, $late->money),
    ]),
));

// 4. An entry that does not balance is a bug in the posting rule, so it throws.
try {
    JournalEntry::of(JournalSource::fromEvent('typo'), Instant::of(1_770_000_000), new Vector([
        JournalLine::debit($receivable, Money::of('950.00', 'GBP')),
        JournalLine::credit($rent, Money::of('905.00', 'GBP')),
    ]));
    $unbalanced = 'accepted';
} catch (UnbalancedJournalEntry $exception) {
    $unbalanced = $exception->getMessage();
}

$summary = [
    'entry' => journal_rows($entry),
    'events' => stored_event_names($messages, $id),
    'late_entry' => $refusal->isErr() ? $refusal->unwrapErr()->message() : 'accepted',
    'unbalanced_entry' => $unbalanced,
];

print_when_run_directly(__FILE__, $summary);

return $summary;
