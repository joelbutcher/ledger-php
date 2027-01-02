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
- [How big a ledger can get](#how-big-a-ledger-can-get)
- [Events](#events)
- [What it refuses](#what-it-refuses)

---

## Storing a ledger

The ledger is an ordinary EventSauce aggregate root, stored through an EventSauce message repository.
Your event store must do four things, or the books can be damaged without an error:

1. **Refuse a version twice.** Put a **unique** index on the stream id and version. It is what stops two
   processes posting the same source at the same time. Without it, both are stored, and the ledger
   replays them without complaint. EventSauce's
   [default table schema](https://eventsauce.io/docs/message-storage/repository-table-schema/) declares
   that index as an ordinary `KEY`, so check yours:

   ```sql
   CREATE UNIQUE INDEX ledger_events_stream ON ledger_events (aggregate_root_id, version);
   ```

2. **Save all of a posting or none of it.** One posting writes several events: the accounts it opens, the
   transaction and the entry. A store that writes them one at a time, outside a database transaction, can
   stop halfway and leave a transaction with no entry.

3. **Read a stream back in version order.** Replay trusts the order it is given. Sort by the version column,
   not by insertion or time.

4. **Fail when a payload can't be encoded.** EventSauce's Doctrine repository passes no JSON flags by
   default, and then stores an empty payload when encoding fails. Pass `JSON_THROW_ON_ERROR`. The ledger
   refuses text that is not valid UTF-8 itself, but this also covers any other events in your store.

The ledger ships the first three as [tests to run against your own store](testing.md#your-event-store).

With `eventsauce/message-repository-for-doctrine`:

```php
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use EventSauce\EventSourcing\Serialization\ConstructingPayloadSerializer;
use EventSauce\IdEncoding\StringIdEncoder;
use EventSauce\MessageRepository\DoctrineMessageRepository\DoctrineMessageRepository;
use JoelButcher\Ledger\Infra\LedgerClassNames;

$messageRepository = new DoctrineMessageRepository(
    $connection,
    'ledger_events',
    new ConstructingMessageSerializer(LedgerClassNames::inflector('acme'), new ConstructingPayloadSerializer()),
    JSON_THROW_ON_ERROR,
    null,
    new StringIdEncoder(),                    // the default encoder accepts only UUIDs
);
```

Pass the payload serializer, as above. If you leave it out, EventSauce chooses one from the environment
variable `EVENTSAUCE_DEFAULT_SERIALIZER`. With `object-mapper`, a posting can't be saved, and the ledger's other
events are stored in a different shape.

What the ledger needs from you is a **prefix** for its stored names, chosen once and never changed:

```php
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\LedgerClassNames;

$ledgers = new EventSourcedLedgerRepository(
    $messageRepository,                       // your event store
    LedgerClassNames::inflector('acme'),
);
```

It also takes an optional message dispatcher, to feed projections, and a message decorator, to add headers of
your own such as an actor or a correlation id. Type-hint `Contracts\LedgerRepository` where you use it.

Use this repository rather than EventSauce's `EventSourcedAggregateRootRepository`. Without an inflector,
EventSauce makes stored names from PHP class names and says nothing, and what is stored can't be renamed. This
one requires the inflector and refuses any that doesn't give the ledger's classes their names. It can't see
inside your message repository, so give your serializer the same inflector, as above.

With the prefix `acme`, the ledger's events are stored as `acme.ledger.journal_entry_posted` and so on,
its id type as `acme.ledger_id` and the aggregate as `acme.ledger`. If your store holds other
aggregates too, pass their names as a second argument, `LedgerClassNames::inflector('acme', $yourNames)`,
which refuses a class or a name used twice. Give that one inflector to both the serializer and the repository. The
[reference](reference/event-names.md) lists every name.

At boot, register every transaction type the ledger may store, before the first stream is read. See
[Extending](extending.md#registering-a-transaction-type-package).

## Opening a ledger and posting

```php
use JoelButcher\Ledger\Contracts\LedgerId;

$ledger = $ledgers->retrieve(LedgerId::fromString('books-1'));

$ledger->recordEntry($entry->source, $entry)
    ->expect('the books are open');     // in production, handle Err(ClosedAccountingPeriod)

$ledgers->persist($ledger);
```

Always start from `retrieve()`, for the first posting as well: books that were never stored come back
empty. `Ledger::open()` also gives an empty ledger, but it does not look at the store. Called for books
that already exist, it has forgotten every posted source and closed period, so use it only in tests or
for an id you know is new.

There are two ways to post:

- `recordTransaction(Transaction, JournalEntry)` records a movement of money and the entry that posts
  it, together.
- `recordEntry(JournalSource, JournalEntry)` posts an entry with no transaction behind it, such as a
  sale being agreed. Its source must come from `JournalSource::fromEvent()`.

Both return `Result<JournalSource, ClosedAccountingPeriod>`. The only expected refusal is an entry dated
inside a closed period. Everything else that can go wrong is a wiring mistake and throws.

Never ignore the result: an `Err` means nothing was recorded. Both methods are marked `#[\NoDiscard]`, so
PHP 8.5 and later warn when it is ignored, and PHPStan reports it on every version.

Each source can be posted **once**. Posting it again throws `SourceAlreadyPosted`, because it would
double-post. So the code that posts must be idempotent per source: give each entry a
stable source reference, such as `sale:{invoice id}`, and a redelivered message is refused instead of
posted twice. Across processes, that promise rests on the
[unique index](#storing-a-ledger).

A queue consumer can treat that refusal as success, because the posting is already in the books:

```php
use JoelButcher\Ledger\Contracts\SourceAlreadyPosted;

try {
    $ledger->recordEntry($entry->source, $entry)->expect('the books are open');
    $ledgers->persist($ledger);
} catch (SourceAlreadyPosted $refusal) {
    $logger->info('Already posted.', ['source' => $refusal->source->reference]);
}
```

That holds whatever has changed since the posting was stored: a source in the books is reported as a repeat
even when its transaction type has been retired or its period closed.

Two other refusals look similar but mean that the posting is **not** in the books. Neither is a
`SourceAlreadyPosted`, so the consumer above fails on them instead of acknowledging the message:

- `SourcePostedDifferently`: the source already posted different money. Your references collide, or your
  posting rule changed between two deliveries. A different date is not different money, so an entry dated
  "now" can be redelivered.
- `LedgerNotReloaded`: this same `$ledger` object recorded the source, so the ledger can't tell whether it
  was saved. Load the ledger again and repeat the posting.

### Keeping projections complete

EventSauce saves first and tells your dispatcher second. If the dispatcher fails, or the process dies between
the two, the posting is stored and the projection never hears of it. Redelivering the message doesn't help: the
ledger answers `SourceAlreadyPosted`, the consumer acknowledges it, and the projection stays wrong for good.

So don't let a projection depend on a dispatcher that runs after the save. Any of these is safe:

- **Write the projection in the same database transaction** as the events, so both are saved or neither is. The
  dispatcher must be synchronous, and your transaction must be around `persist()`.
- **Use an outbox**: store each message a second time in the same transaction, and have a worker deliver it from
  there until it succeeds. EventSauce ships one, a
  [transactional message repository](https://eventsauce.io/docs/message-outbox/).
- **Catch up from the store**: have the projection remember the last position it has read, and page through your
  message repository from there. Take care with a position that is an auto-increment id: two saves can commit in
  the opposite order to their ids, and a reader that has already passed the higher id never sees the lower one.

An outbox and a catch-up can both deliver a message more than once. Key what you write on the stream id and version, so that
a repeat changes nothing. Whichever you choose, keep a way to rebuild the projection from the stored events.

### When two processes post at once

Both load the ledger at the same version, and the unique index lets only one of them save. The other
gets EventSauce's `UnableToPersistMessages`, and nothing of its posting is stored. Load the ledger again
and repeat the posting:

```php
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use EventSauce\EventSourcing\UnableToPersistMessages;

for ($attempt = 1; ; $attempt++) {
    $ledger = $ledgers->retrieve($id);
    $ledger->recordEntry($entry->source, $entry)->expect('the books are open');

    try {
        $ledgers->persist($ledger);
        break;
    } catch (UnableToPersistMessages $exception) {
        if ($attempt === 5 || !$exception->getPrevious() instanceof UniqueConstraintViolationException) {
            throw $exception;
        }

        usleep(random_int(1_000, 50_000) * $attempt);     // so the same two don't collide again
    }
}
```

Never save the same `$ledger` object again after a failure: it no longer holds the events, so saving it
stores nothing. Posting the source on it again throws `LedgerNotReloaded`. If you save inside a database
transaction of your own, roll it back and repeat the whole transaction.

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
- Amounts are stored as a decimal and an ISO 4217 code, so use an ISO currency at its standard number of
  decimals. The ledger refuses an amount that would not read back the same, such as pounds to four places,
  and one in a Brick context other than the default, such as an amount rounded for cash.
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

What the ledger records is the transaction as its codec reads it back, not the object you passed. Changing
that object afterwards changes nothing in the books. If you implement `Contracts\Transaction` yourself, its
`money()` must be positive too: the ledger refuses one that isn't.

[`examples/01-post-a-transaction.php`](../examples/01-post-a-transaction.php) runs this end to end.

## Accounting periods

```php
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;

$ledger->closePeriod(new AccountingPeriod('2026-01', Instant::of(1_769_904_000)));   // 2026-02-01T00:00:00Z

$ledger->recordEntry($lateEntry->source, $lateEntry)->match(
    err: fn (ClosedAccountingPeriod $refusal) => $this->parkForReview($refusal->message()),
    ok: fn () => null,
);
// "The ledger is closed through 2026-02-01T00:00:00Z and cannot accept an entry dated 2026-01-15T00:00:00Z."
```

- A late fact is an expected outcome, so it comes back as `Err(ClosedAccountingPeriod)` and nothing is
  recorded. A wiring mistake in the same entry, such as an account of the wrong type, throws first.
  Deciding which open period it belongs in is an accounting judgement; the ledger will not
  guess.
- Closes only move forward. Closing at or before the current boundary throws.
- **A close is permanent.** There is no reopen. The ledger has no clock, so it can't tell that a date is
  wrong: pass milliseconds where seconds are expected and the books close for thousands of years, and only
  editing the stored stream or starting a new ledger gets them back. Check the date in your own code
  first, for example that it is not in the future.
- Closing a period does not stop the ledger. Entries dated after the boundary are accepted as usual.

## Correcting a mistake

Entries are never amended. Post the mirror image instead:

```php
$ledger->reverse($wrongEntry, JournalSource::fromEvent('sale:inv-1:cancelled'), $now)
    ->expect('the books are open');     // in production, handle Err(ClosedAccountingPeriod)
```

`reverse()` swaps every line's side and posts the result under a source of its own. `$wrongEntry` is the entry
as you posted it, with its `reverses` if it had one: build it again from your own records, or read it from a
projection. The ledger refuses one that differs from what it posted.

Only one reversal of an entry can stand, so a refund and a cancellation of the same sale can't both undo it:

| Refusal | Means | In a queue consumer |
|---|---|---|
| `SourceAlreadyPosted` | this same reversal is stored | acknowledge the message |
| `EntryAlreadyReversed` | a reversal under another source is stored, named by `$reversedBy` | acknowledge it, if all you wanted was the entry undone |
| `EntryPartlyCorrected` | something else corrects the entry, but it is **not** undone | have someone look: trying again won't help |
| `EntryNotPosted` | the original isn't in this ledger | try again a few times, if messages can arrive out of order |

The reversal is dated like any other entry, so a closed period refuses it too, and the mistake then stays
uncorrected until you post the reversal into an open one. To undo a reversal, reverse the reversal. The original
then stands again, and can be reversed again.

The reversal stores the source of the entry it undoes, as `$entry->reverses`, so an auditor can follow a
correction back to its original.

### Correcting part of an entry

Build the entry yourself, pass the original's source as the last argument of `JournalEntry::of()`, and post it
with `recordEntry()`, or with `recordTransaction()` if money moved. Neither checks that link, because one entry
may need several corrections, and a correction may be for an entry in an earlier year's ledger. So neither can
tell when the corrections add up to too much, or when the entry is already reversed. Use `reverse()` to undo all
of an entry.

After a partial correction `reverse()` refuses the original, because undoing all of it would correct too much.
Post what is left with `recordEntry()`, or reverse the correction first.

`reverse()` sees only the ledger it is called on, and only corrections that name the original in `reverses`.

## How big a ledger can get

Loading a ledger replays its whole stream, and every posting loads it first. Without
[snapshots](#snapshots), the cost grows in a straight line with the number of entries:

| Entries | Load time | Memory kept | Database size |
|---|---|---|---|
| 1,000 | 0.02 s | 0.5 MB | 1.4 MB |
| 10,000 | 0.15 s | 1.6 MB | 11.2 MB |
| 100,000 | 1.39 s | 10.5 MB | 86.5 MB |

Measured once at `v0.1.0`, on a laptop with PHP 8.5, SQLite and 5,000 accounts. From `v0.2.0` a ledger also
remembers what each source posted, which adds about 0.3 s and 6.5 MB at 100,000 entries. Measure your own
store before relying on these.

Writers to one ledger also compete: each posting needs the next version, so two at once means one
[retries](#when-two-processes-post-at-once).

A snapshot shortens the load, but not the queue of writers. When that starts to hurt, split the books: one ledger per legal entity, or a new one each financial year
that starts with an entry carrying the closing balances forward. The ledger refuses a repeated source, a
changed account type and a closed period only **within one ledger**, so a source must always go to the same
one. For balances and reports, build a projection from the [events](#events) rather than loading the
ledger.

### Snapshots

A snapshot stores what a ledger remembers, so that loading it replays only the events that came after. Pass an
EventSauce `SnapshotRepository` of your own, and `retrieve()` uses it:

```php
$ledgers = new EventSourcedLedgerRepository(
    $messageRepository,
    LedgerClassNames::inflector('acme'),
    snapshots: $snapshotRepository,           // yours
);

$ledgers->storeSnapshot($id);                 // now and then, for example from a nightly job
```

At 100,000 entries, rebuilding a ledger from its snapshot took about 0.01 s in place of 1.1 s, not counting the
database. The snapshot was 5.4 MB of JSON, so check that your column can hold it.

- **What to store.** `$snapshot->state()` is a plain array that survives JSON. Keep it with the ledger's id and
  `$snapshot->aggregateRootVersion()`, one row for each ledger, and replace the row each time.
- **A snapshot is a cache.** The events are still the books, so you can delete every snapshot at any time. The ledger
  replays the whole stream instead of using one that another version of this package wrote, or one whose last event
  is no longer in the stream, as after a rollback. After you upgrade, store new ones: until then loading may be as
  slow as without them. If a stored row can't be decoded, return `null` from your repository.
- **Store new ones when you change history.** If you edit stored rows, restore an older event store, or change how
  events are read, such as with an upcaster, delete the old snapshots first. The ledger can't notice every such
  change.
- **`storeSnapshot()` replays the whole stream**, so run it from a job rather than after each posting. It never uses
  an object you have posted to, because that may hold a posting that was never saved. `$ledger->createSnapshot()`
  refuses such an object too.

## Events

| Event name | Class | Recorded when |
|---|---|---|
| `{prefix}.ledger.account_opened` | `AccountOpened` | an entry first uses an account |
| `{prefix}.ledger.transaction_recorded` | `TransactionRecorded` | `recordTransaction()` succeeds |
| `{prefix}.ledger.journal_entry_posted` | `JournalEntryPosted` | `recordTransaction()`, `recordEntry()` or `reverse()` succeeds |
| `{prefix}.ledger.accounting_period_closed` | `AccountingPeriodClosed` | `closePeriod()` |

Event classes live in `Core\Events`. The [stability page](stability.md#frozen-from-v010) has their
stored shapes.

### When it happened and when it was recorded

Every posting has two dates, and an auditor will ask for both:

| Date | Where | Set by |
|---|---|---|
| When it takes effect | `occurred_at` in the payload, `$event->entry->occurredAt` | you |
| When it was recorded | the header `__time_of_recording`, `$message->timeOfRecording()` | EventSauce, as it saves |

They differ whenever something is posted late or backdated. Accounting periods look only at the first, so an entry
dated in the past is accepted as long as its period is still open. To list what was backdated, compare the two in
a projection:

```php
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;

final readonly class PostingDates implements MessageConsumer
{
    public function handle(Message $message): void
    {
        $event = $message->payload();

        if ($event instanceof JournalEntryPosted) {
            $this->store(                                         // yours
                $event->entry->source->reference,
                effective: $event->entry->occurredAt,             // Brick\DateTime\Instant
                recorded: $message->timeOfRecording(),            // DateTimeImmutable
            );
        }
    }
}
```

The recording time is the clock of the machine that saved it. Sort by stream version, not by this time: two
machines' clocks can disagree. Like the rest of the stream, keep the header for as long as you keep the books.

## What it refuses

A mistake in the calling code throws `Psl\Exception\InvariantViolationException`. It is a `RuntimeException`, so don't
let code that retries on `RuntimeException` retry it: the same call fails the same way every time. A refusal you may
want to handle has a class of its own, which is a `LogicException`.

| Case | Outcome |
|---|---|
| An entry dated before the close boundary | `Err(ClosedAccountingPeriod)`, nothing recorded |
| Lines that do not balance per currency, or no lines | `UnbalancedJournalEntry` from `JournalEntry::of()` |
| A zero or negative journal line, or a zero or negative `PostedTransaction` | `InvariantViolationException` |
| An id, account code, source reference, provenance reference or period label that is empty or not valid UTF-8 | `InvariantViolationException` |
| A provenance type that is not lower_snake_case | `InvariantViolationException` |
| An entry already posted for its source | `SourceAlreadyPosted` (a `LogicException`) |
| An entry whose source already posted different money | `SourcePostedDifferently` (a `LogicException`) |
| A source recorded twice on one ledger object, or an entry recorded and reversed on one, without loading it again | `LedgerNotReloaded` (a `LogicException`) |
| `reverse()` of an entry this ledger has not posted | `EntryNotPosted` (a `LogicException`) |
| `reverse()` of an entry that another reversal already undoes | `EntryAlreadyReversed` (a `LogicException`) |
| `reverse()` of an entry that is corrected but not undone | `EntryPartlyCorrected` (a `LogicException`) |
| `reverse()` of an entry that differs from the one posted | `InvariantViolationException` |
| An amount that would not read back from storage the same, such as a custom currency scale, or one in a Brick context other than the default | `InvariantViolationException`, or `UnsupportedTransactionType` for the transaction's own amount |
| A transaction whose entry does not match it (other source, time, currency or amount) | `InvariantViolationException` |
| A transaction of your own class whose `money()` is zero or negative | `InvariantViolationException` |
| A transaction-backed source passed to `recordEntry()`, or an entry whose source is not the one passed | `InvariantViolationException` |
| An account code seen again with a different `AccountType` | `InvariantViolationException` |
| A reversal that keeps the source it reverses | `InvariantViolationException` |
| A period close that does not move forward | `InvariantViolationException` |
| A transaction whose type is retired or not registered, or whose payload JSON cannot hold or its codec cannot read back | `UnsupportedTransactionType` |
| A stored transaction whose type nothing registers | `UnsupportedTransactionType`, wrapped in EventSauce's `UnableToReconstituteAggregateRoot` when it comes from `retrieve()`; read it with `getPrevious()` |
