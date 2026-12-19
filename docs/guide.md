# Guide

The ledger is the aggregate `Infra\Ledger`, behind the interface `Contracts\LedgerAggregateRoot`.
Every rule on this page also has a worked scenario in
[`features/ledger.feature`](../features/ledger.feature), run by the test suite with Behat.

- [Storing a ledger](#storing-a-ledger)
- [Opening a ledger and posting](#opening-a-ledger-and-posting)
- [Journal entries](#journal-entries)
- [Recording a transaction](#recording-a-transaction)
- [Accounting periods](#accounting-periods)
- [Correcting a mistake](#correcting-a-mistake)
- [Events](#events)
- [What it refuses](#what-it-refuses)

---

## Storing a ledger

The ledger is an ordinary EventSauce aggregate root, so any EventSauce message repository stores it.
What it needs from you is a **prefix** for its stored names, chosen once and never changed:

```php
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use JoelButcher\Ledger\Infra\Ledger;
use JoelButcher\Ledger\Infra\LedgerClassNames;

$inflector = LedgerClassNames::inflector('acme');

$ledgers = new EventSourcedAggregateRootRepository(
    Ledger::class,
    $messageRepository,                       // your event store
    null,
    new DefaultHeadersDecorator($inflector),
    $inflector,
);
```

With the prefix `acme`, the ledger's events are stored as `acme.ledger.journal_entry_posted` and so on,
its id type as `acme.ledger_id` and the aggregate as `acme.ledger`. If your store holds other
aggregates too, merge `LedgerClassNames::map('acme')` into your own class-name map. The
[reference](reference/event-names.md) lists every name.

At boot, register every transaction type the ledger may store, before the first stream is read. See
[Extending](extending.md#registering-a-transaction-type-package).

## Opening a ledger and posting

```php
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Infra\Ledger;

$ledger = Ledger::open(LedgerId::fromString('books-1'));

$ledger->recordEntry($entry->source, $entry)
    ->expect('the books are open');     // in production, handle Err(ClosedAccountingPeriod)

$ledgers->persist($ledger);
```

There are two ways to post:

- `recordTransaction(Transaction, JournalEntry)` records a movement of money and the entry that posts
  it, together.
- `recordEntry(JournalSource, JournalEntry)` posts an entry with no transaction behind it, such as a
  sale being agreed. Its source must come from `JournalSource::fromEvent()`.

Both return `Result<JournalSource, ClosedAccountingPeriod>`. The only expected refusal is an entry dated
inside a closed period. Everything else that can go wrong is a wiring mistake and throws.

Each source can be posted **once**. A second entry for the same source throws `LogicException`,
because it would double-post. So the code that posts must be idempotent per source: give each entry a
stable source reference, such as `sale:{invoice id}`, and a redelivered message is refused instead of
posted twice.

The ledger opens accounts as it first sees them (`{prefix}.ledger.account_opened`) and refuses the same
code later with a different `AccountType`.

## Journal entries

```php
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use Psl\Collection\Vector;

$entry = JournalEntry::of(JournalSource::fromEvent('sale:inv-1'), $occurredAt, new Vector([
    JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of('120.00', 'GBP')),
    JournalLine::credit(new AccountReference(AccountType::Income, 'sales'), Money::of('100.00', 'GBP')),
    JournalLine::credit(new AccountReference(AccountType::Liability, 'sales_tax'), Money::of('20.00', 'GBP')),
]));
```

- `JournalEntry::of()` sums debits and credits **per currency** and throws `UnbalancedJournalEntry` on
  any difference, or when there are no lines.
- `JournalLine` amounts are strictly positive. The side carries the direction, never the sign.
- The ledger never chooses accounts. Building the entry is your posting rule's job.

## Recording a transaction

```php
use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;

$charge = new PostedTransaction(
    TransactionId::fromString('txn-1'),
    new RentCharged(),                              // a registered type of yours
    Money::of('950.00', 'GBP'),                     // always positive
    new Provenance('lease', 'lease-7'),             // what produced the fact
    $chargedAt,
);

// Your posting rule: the type's direction orients the pair.
$pair = $charge->type->direction()->orient(new AccountPair($receivable, $rent));

$entry = JournalEntry::of(JournalSource::fromTransaction($charge->id), $charge->occurredAt, new Vector([
    JournalLine::debit($pair->debit, $charge->money),
    JournalLine::credit($pair->credit, $charge->money),
]));

$ledger->recordTransaction($charge, $entry)->expect('the books are open');
```

The ledger checks that the entry posts this transaction: its source is the transaction's id, its time
is the transaction's time, every line is in the transaction's currency, and each side moves
`amountPerSide()`. A transaction whose type is not registered is refused with
`UnsupportedTransactionType`, because it could not be read back.

[`examples/01-post-a-transaction.php`](../examples/01-post-a-transaction.php) runs this end to end.

## Accounting periods

```php
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;

$ledger->closePeriod(new AccountingPeriod('2026-01', Instant::of(1_769_904_000)));   // 2026-02-01T00:00Z

$ledger->recordEntry($lateEntry->source, $lateEntry)->match(
    err: fn (ClosedAccountingPeriod $refusal) => $this->parkForReview($refusal->message()),
    ok: fn () => null,
);
// "The ledger is closed through 2026-02-01T00:00Z and cannot accept an entry dated 2026-01-15T00:00Z."
```

- A late fact is an expected outcome, so it comes back as `Err(ClosedAccountingPeriod)` and nothing is
  recorded. Deciding which open period it belongs in is an accounting judgement; the ledger will not
  guess.
- Closes only move forward. Closing at or before the current boundary throws.
- Closing a period does not stop the ledger. Entries dated after the boundary are accepted as usual.

## Correcting a mistake

Entries are never amended. Post the mirror image instead:

```php
$reversal = $wrongEntry->reversedAs(JournalSource::fromEvent('sale:inv-1:reversed'), $now);

$ledger->recordEntry($reversal->source, $reversal);
```

`reversedAs()` swaps every line's side and gives the reversal its own source (passing the original
source throws). The reversal is dated like any other entry, so a closed period refuses it too.

## Events

| Event name | Class | Recorded when |
|---|---|---|
| `{prefix}.ledger.account_opened` | `AccountOpened` | an entry first uses an account |
| `{prefix}.ledger.transaction_recorded` | `TransactionRecorded` | `recordTransaction()` succeeds |
| `{prefix}.ledger.journal_entry_posted` | `JournalEntryPosted` | `recordTransaction()` or `recordEntry()` succeeds |
| `{prefix}.ledger.accounting_period_closed` | `AccountingPeriodClosed` | `closePeriod()` |

Event classes live in `Core\Events`. The [stability page](stability.md#frozen-from-v010) has their
stored shapes.

## What it refuses

| Case | Outcome |
|---|---|
| An entry dated before the close boundary | `Err(ClosedAccountingPeriod)`, nothing recorded |
| Lines that do not balance per currency, or no lines | `UnbalancedJournalEntry` from `JournalEntry::of()` |
| A zero or negative journal line, or a zero or negative transaction | `InvalidArgumentException` |
| An empty account code, source reference, provenance reference or period label | `InvalidArgumentException` |
| A provenance type that is not lower_snake_case | `InvalidArgumentException` |
| A second entry for a source already posted | `LogicException` |
| A transaction whose entry does not match it (other source, time, currency or amount) | `LogicException` |
| A transaction-backed source passed to `recordEntry()`, or an entry whose source is not the one passed | `LogicException` |
| An account code seen again with a different `AccountType` | `LogicException` |
| A reversal that keeps the source it reverses | `LogicException` |
| A period close that does not move forward | `LogicException` |
| A transaction type that is not registered, or a stored name that is unknown or retired | `UnsupportedTransactionType` |
