<h1>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="art/logo-dark.svg">
    <img src="art/logo-light.svg" alt="Ledger PHP" height="64">
  </picture>
</h1>

![Status: public beta](https://img.shields.io/badge/status-public%20beta-orange)

A framework-agnostic, event-sourced double-entry ledger for PHP 8.4 to 8.6, built on
[EventSauce](https://eventsauce.io).

It keeps a set of books as a stream of facts. Every journal entry must balance in each currency it
uses, or it is refused. Entries are never edited: a mistake is put right by posting the opposite
entry. Closing a period signs its books off, and from then on the ledger refuses anything dated
inside it, so the figures it closed with stay the same however often the stream is replayed.

The ledger is deliberately small. It knows accounts, journal entries, transactions and periods, and
nothing about what your money is for. It ships no chart of accounts, no transaction types, no posting
rules, and no HTTP, database, queue or framework code. Those are yours, and the
[extension points](docs/extending.md) are where they plug in.

> **Public beta.** The betas freeze what this package writes into your storage, and the PHP API
> may still change until `v1.0.0`. See [Public beta](#public-beta).

---

## Install

```bash
composer require joelbutcher/ledger
```

It needs PHP 8.4, 8.5 or 8.6. It depends on EventSauce, `brick/money`, `brick/date-time`, the PHP
Standard Library and `gosuperscript/monads`, and on no framework.

## Thirty seconds

```php
use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use Psl\Collection\Vector;

// $ledgers is an EventSauce aggregate-root repository: see "Storing a ledger" in the guide.
$ledger = $ledgers->retrieve(LedgerId::fromString('books-1')); // empty the first time

$sale = JournalSource::fromEvent('sale:inv-1');
$entry = JournalEntry::of($sale, Instant::now(), new Vector([
    JournalLine::debit(new AccountReference(AccountType::Asset, 'receivable'), Money::of('120.00', 'GBP')),
    JournalLine::credit(new AccountReference(AccountType::Income, 'sales'), Money::of('120.00', 'GBP')),
]));

$ledger->recordEntry($sale, $entry)->expect('the books are open');
$ledgers->persist($ledger);
```

> **Your event store needs a unique index on the stream id and version.** Without it, two processes can
> post the same sale twice. EventSauce's default table schema doesn't have one. See
> [Storing a ledger](docs/guide.md#storing-a-ledger).

Store it under names of your own choosing, with a prefix you pick once and keep:

```php
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\LedgerClassNames;

$inflector = LedgerClassNames::inflector('acme');   // acme.ledger.journal_entry_posted, acme.ledger_id, ...

$ledgers = new EventSourcedLedgerRepository($messageRepository, $inflector);
```

`$messageRepository` is your EventSauce message repository. Give its serializer the same inflector:
`new ConstructingMessageSerializer($inflector, new ConstructingPayloadSerializer())`.

## Documentation

- [Concepts](docs/concepts.md): accounts, journal entries, transactions, periods, and what the
  ledger decides versus what you decide.
- [Guide](docs/guide.md): opening a ledger, posting, closing a period, correcting a mistake, and
  everything it refuses.
- [Extending](docs/extending.md): your own transaction types, registering a package of them, and
  writing a transaction codec.
- [Stability](docs/stability.md): every string the ledger writes into storage, frozen.
- [Testing](docs/testing.md): testing code built on the ledger.
- Reference: [event names](docs/reference/event-names.md), [class names](docs/reference/class-names.md).
- [Examples](examples/README.md): small runnable scripts.

## Public beta

The betas are numbered as `0.x` minor releases; `v0.1.0` is the first.

- **What you store is stable.** Event names, stored class names, payload shapes, enum values and
  the registry's naming rules are frozen from `v0.1.0`, and pinned by tests. See
  [Stability](docs/stability.md).
- **The PHP API may still change** between betas. Every break is listed in the
  [changelog](CHANGELOG.md) with an upgrade note.

<!-- used-by --> This ledger was extracted from `joelbutcher/billing`, an event-sourced billing core.
A forthcoming release of that package is planned to build its own ledger on top of this one, under the
stored-name prefix `billing`.

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md). Report a vulnerability privately, as
[SECURITY.md](SECURITY.md) describes.

## License

MIT. See [LICENSE](LICENSE).
