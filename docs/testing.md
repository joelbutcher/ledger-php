# Testing

How to test code built on the ledger: your posting rules, your transaction types and codecs, and the
aggregates you write yourself.

- [Posting rules](#posting-rules)
- [The registry in tests](#the-registry-in-tests)
- [Aggregate scenarios](#aggregate-scenarios)
- [Codecs](#codecs)
- [Your event store](#your-event-store)

## Posting rules

A posting rule turns a fact into a `JournalEntry`, so test it as a pure function: build the fact, post
it, and assert on the lines. `JournalEntry::of()` has already proved the entry balances, so assert what
only your rule knows: which accounts, which sides.

```php
$entry = $rule->post($charge);

self::assertSame('receivable:tenant_7', $entry->lines[0]->account->code);
self::assertSame(JournalSide::Debit, $entry->lines[0]->side);
```

Then record it on a ledger, to prove the entry matches its transaction:

```php
Ledger::open(LedgerId::fromString('books-1'))
    ->recordTransaction($charge, $rule->post($charge))
    ->expect('the books are open');
```

## The registry in tests

`TransactionTypeRegistry::global()` is process-wide, and registration into it is idempotent. Tests that
record or replay transactions can register your package in `setUp()`; doing it in every test is
harmless.

To test a registration rule itself, never touch the global registry. Build one:

```php
$registry = TransactionTypeRegistry::empty()->withPackage(new RentPackage());

self::assertSame('acme/rent', $registry->ownerOf('rent_charged'));
```

## Aggregate scenarios

`Testing\Scenario\AggregateScenario` is a given/when/then DSL for any EventSauce aggregate root,
including the ledger. It asserts what an aggregate **records**, not what it returns:

```php
use JoelButcher\Ledger\Testing\Scenario\AggregateScenario;

AggregateScenario::for(Ledger::class, LedgerId::fromString('books-1'))
    ->given(new AccountingPeriodClosed($january))
    ->when(static fn(Ledger $ledger) => $ledger->closePeriod($january))
    ->thenFailsWith(InvariantViolationException::class, 'a close must move forward');
```

- `given()` replays events through the aggregate's `apply*` methods, so history is never reported as
  newly recorded.
- `thenFailsWith()` asserts the exception class, a message substring, and that nothing was recorded.
  Always pass the message: several guards throw the same class.
- `andState()` and `thenState()` assert the state the aggregate was left in.

It needs PHPUnit, which the ledger only suggests.

A ledger built by a scenario uses the global registry. To test one with [a registry of its
own](extending.md#a-registry-for-each-ledger), post to `Ledger::open($id, $types)` and assert on what
`releaseEvents()` returns.

## Codecs

A codec's stored shape is permanent, so pin it with literal JSON:

```php
self::assertSame(
    '{"id":"txn-1","type":"x_memo_transfer","money":{"amount":"70.00","currency":"GBP"},"memo":"paid early",'
    . '"occurred_at":{"second":1750000000,"nano":0}}',
    json_encode(new TransactionRecorded($memo)->toPayload(), JSON_THROW_ON_ERROR),
);
```

`toPayload()` uses the global registry. For a ledger with [a registry of its
own](extending.md#a-registry-for-each-ledger), pin
`new LedgerPayloadSerializer($types)->serializePayload(new TransactionRecorded($memo))` instead.

The ledger refuses to record a fact its codec does not read back, but only when one is recorded, so prove
the round trip in a test too: serialize a `TransactionRecorded` through EventSauce's
`ConstructingMessageSerializer` with `LedgerClassNames::inflector()`, unserialize it, and compare the
fact. Once a version is released, keep a stored payload from it as a fixture, and require every later
version to read it.

## Your event store

The [guide](guide.md#storing-a-ledger) lists what the ledger needs from an event store.
`Testing\Storage\MessageRepositoryTestCase` checks it. Extend it, and build the repository as your application
does, on the kind of database it uses in production:

```php
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Ledger\Infra\LedgerClassNames;
use JoelButcher\Ledger\Testing\Storage\MessageRepositoryTestCase;

final class LedgerStoreTest extends MessageRepositoryTestCase
{
    protected function emptyRepository(): MessageRepository
    {
        $this->connection->executeStatement('DELETE FROM ledger_events');

        return new LedgerMessageRepository($this->connection);      // yours
    }

    protected function inflector(): ClassNameInflector
    {
        return LedgerClassNames::inflector('acme');
    }
}
```

It fails if the store accepts a version twice, keeps part of a refused save, reads events back out of order or
changed, or mixes two streams. A refusal must be EventSauce's `UnableToPersistMessages`, which the guide's
[retry loop](guide.md#when-two-processes-post-at-once) relies on.

It can't tell whether two processes would wait for each other, or whether your projections are
[complete](guide.md#keeping-projections-complete).
