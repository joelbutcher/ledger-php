# Extending

The ledger is small, and most of what you build on it lives outside it: your chart of accounts, your
transaction types, and the posting rules that turn a fact into an entry. This page covers the points
where your code plugs in.

- [Your own transaction types](#your-own-transaction-types)
- [Registering a transaction-type package](#registering-a-transaction-type-package)
- [A transaction codec](#a-transaction-codec)
- [Stored names under your prefix](#stored-names-under-your-prefix)
- [Every extension point](#every-extension-point)

## Your own transaction types

A transaction type implements `Contracts\TransactionType`:

```php
use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType;

final readonly class DepositHeld implements TransactionType
{
    public function wireName(): string
    {
        return 'x_deposit_held';      // stored with every transaction of this type, forever
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }
}
```

An application registers its own types at boot, with the codec that stores them. Application names
must start with `x_`, which no package may use, so a package you install later can never claim one of
your names:

```php
use JoelButcher\Ledger\Core\PostedTransactionCodec;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;

TransactionTypeRegistry::registerApplication(new PostedTransactionCodec(), new DepositHeld());
```

A backed enum can list several types at once, because each case is a type of its own:

```php
enum LeasePayment: string implements TransactionType
{
    case Charge = 'x_lease_charge';
    case Refund = 'x_lease_refund';

    public function wireName(): string
    {
        return $this->value;
    }

    public function direction(): Direction
    {
        return match ($this) {
            self::Charge => Direction::Forward,
            self::Refund => Direction::Reverse,
        };
    }
}

TransactionTypeRegistry::registerApplication(new PostedTransactionCodec(), ...LeasePayment::cases());
```

Renaming a case is safe, but changing its value is not: the value is what is stored.

Every name is lower_snake_case (`/^[a-z]+(_[a-z]+)*\z/`). A name that is malformed, already claimed by
another type, or retired is refused with a `Psl\Exception\InvariantViolationException` at registration, so a mistake
shows up at boot rather than in a stream. So is a type registered again with a different codec class.

## Registering a transaction-type package

A library that ships transaction types registers them as a **package**: one object that names the
library, lists its types, names the codec that stores them, and lists the types it has retired.

```php
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionTypePackage;
use JoelButcher\Ledger\Core\PostedTransactionCodec;

final readonly class RentPackage implements TransactionTypePackage
{
    public function name(): string
    {
        return 'acme/rent';
    }

    public function types(): array
    {
        return [new RentCharged(), new RentReturned()];
    }

    public function retired(): array
    {
        return [new RentAdjusted()];  // an earlier release recorded it; now it is only read
    }

    public function codec(): TransactionCodec
    {
        return new PostedTransactionCodec();
    }
}

TransactionTypeRegistry::registerPackage(new RentPackage());
```

The rules every registrant shares:

- **A name means one thing.** Registering a name for a second type, or a type under a second name,
  is refused. Registering the same type under the same name again, in a later call, is a no-op, so a
  boot that runs twice is harmless. Listing a type twice in one call is refused: that is a mistake in
  the list.
- **Package names never start with `x_`.** That prefix is for applications, and a package may not
  retire an `x_` name either.
- **A retired type is read, never recorded.** To stop using a type, move it from `types()` to
  `retired()`; don't delete it. Recording it throws `UnsupportedTransactionType`, while ledgers that
  already hold its facts load as before, through the package's `codec()`. No package and no
  application may register a retired name again, so old streams can never be misread as something new.
- **Removing a registration makes ledgers unreadable.** If a ledger holds one fact of a type nothing
  registers, the whole ledger fails to load. So never uninstall a type package whose types you have
  recorded, and keep an application type registered after you stop recording it.
- **Names are owned.** `ownerOf($wireName)` reports the package that registered or retired a name, or
  `application` for an application's.

`TransactionTypeRegistry::global()` is the registry the ledger reads at record and replay time, unless you
[give it another](#a-registry-for-each-ledger). `registerPackage()` and `registerApplication()` add to it.
To check a set of registrations without touching it, build your own:
`TransactionTypeRegistry::empty()->withPackage(...)->withApplication(...)` returns a new registry each time.

Register before the first stream is read. A package that wants to be ready with no boot code can
register from a file in Composer's `autoload.files`.

[`examples/02-register-a-type-package.php`](../examples/02-register-a-type-package.php) shows a package,
an application type and each refusal.

### A registry for each ledger

Most applications need only the global registry. If one process holds two kinds of ledger that store a type
through different codecs, or must not share their types, give each its own registry. Pass it in two places:

```php
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Ledger\Infra\EventSourcedLedgerRepository;
use JoelButcher\Ledger\Infra\LedgerPayloadSerializer;

$types = TransactionTypeRegistry::empty()->withPackage(new RentPackage());

$serializer = new ConstructingMessageSerializer($inflector, new LedgerPayloadSerializer($types));
$ledgers = new EventSourcedLedgerRepository($messageRepository, $inflector, types: $types);
```

`$serializer` goes to your message repository, as in the [guide](guide.md#storing-a-ledger), and to anything else
that reads the stored messages, such as a queue. **Use the same registry in both places.** The repository's one
checks a transaction before it is recorded, and the serializer's one stores it. The ledger can't compare them,
because the serializer is inside your message repository. With two different ones, a transaction can fail to save,
or be stored in a shape that was never checked.

Load the ledger from the repository with `retrieve()`, which also works for one that doesn't exist yet. If you use
`Ledger::open($id, $types)` instead, pass the registry there too. The repository refuses to save a ledger that was
opened with another one.

Build the registry completely before you pass it on. `registerPackage()` and `registerApplication()` don't add to
one you already hold, not even to the one `TransactionTypeRegistry::global()` gave you. To use the global registry,
leave the argument out everywhere, and keep `ConstructingPayloadSerializer`.

Two ledgers with different registries need their own message repositories, and nothing may read a ledger's events
through the other's registry.

## A transaction codec

The ledger stores a recorded transaction as one payload. Its `type` key holds the wire name, and that
name selects the codec registered for it. **Every other key belongs to the codec.**

`PostedTransactionCodec` is the ledger's own codec, for `PostedTransaction`:

```json
{"id": "txn-1", "type": "rent_charged", "money": {"amount": "950.00", "currency": "GBP"},
 "provenance": {"type": "lease", "reference": "lease-7"}, "occurred_at": {"second": 1767571200, "nano": 0}}
```

When your facts carry more than that, implement `Contracts\Transaction` on your own class and write a
codec for it:

```php
use JoelButcher\Ledger\Contracts\Transaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\Shared\PayloadValues;

final readonly class MemoCodec implements TransactionCodec
{
    public function supports(Transaction $transaction): bool
    {
        return $transaction instanceof MemoTransaction;
    }

    public function encode(Transaction $transaction, string $wireName): array
    {
        // supports() has already been asked, so $transaction is a MemoTransaction.
        return [
            'id' => $transaction->id()->toString(),
            'type' => $wireName,
            'money' => PayloadValues::money($transaction->money()),
            'memo' => $transaction->memo,
            'occurred_at' => PayloadValues::instant($transaction->occurredAt()),
        ];
    }

    public function decode(array $payload, TransactionType $type): Transaction
    {
        return new MemoTransaction(/* read each key back, $type included */);
    }
}
```

- **The whole encode runs before anything is recorded.** A fact the codec does not support, or one it
  would store under the wrong `type`, is refused with `UnsupportedTransactionType` and leaves the
  ledger untouched, rather than being recorded and then failing to save.
- **The payload must be storable as JSON.** Text that is not valid UTF-8 is refused with
  `UnsupportedTransactionType`, before anything is recorded.
- **The payload must read back as the same fact.** Before recording, the registry decodes the payload and
  encodes the result again. If `decode()` throws, or the second payload differs from the first, the fact
  is refused with `UnsupportedTransactionType`. So `encode()` must depend only on the fact: a payload that
  holds the current time, for example, is never the same twice.
- **`encode()` must write `type` as the wire name it is given.** The registry checks, and refuses a
  payload whose `type` is anything else, because the fact would not replay as itself.
- **Key order is yours.** The payload is stored exactly as `encode()` returns it.
- **Encode Brick values through `PayloadValues`**, so money is `{"amount", "currency"}` and time is
  `{"second", "nano"}` like everything else the ledger stores.
- **A stored shape is permanent.** Once a codec has written a payload, every later version must read
  it back. Add keys with a default for older payloads; never rename or remove one.

## Stored names under your prefix

The ledger owns the format of its stored names; you own the prefix. With `acme`:

| API | Returns |
|---|---|
| `Core\LedgerEventNames::under('acme')` | each event class => `acme.ledger.{event}` |
| `Core\LedgerIdentifierNames::under('acme')` | `LedgerId` => `acme.ledger_id` |
| `Infra\LedgerAggregateRootNames::under('acme')` | `Ledger` => `acme.ledger` |
| `Infra\LedgerClassNames::map('acme')` / `inflector('acme')` | all three, merged, for a store that holds only ledgers |

A prefix is lowercase letters and underscores, starting with a letter. Anything else throws
`Psl\Exception\InvariantViolationException`. Pick it once: it is part of every stored name, so changing it orphans every
stream already written.

If your store holds aggregates of your own, pass their names along, and use the one inflector everywhere:

```php
$inflector = LedgerClassNames::inflector('acme', [
    OrderPlaced::class => 'acme.order_placed',
    OrderShipped::class => ['acme.order_shipped', 'acme.order_sent'],   // written as the first, read as either
]);
```

It throws when a class or a name appears twice. If you build the inflector another way, call
`LedgerClassNames::assertNamedBy($inflector)` in a test: it fails when a new version of the ledger adds a class
that your map lacks. The ledger's names always belong to the ledger's own classes; they can't be mapped to
classes of yours.

## Every extension point

| Extension point | For |
|---|---|
| `Contracts\TransactionType` (`wireName`, `direction`) | your transaction types |
| `Contracts\Transaction` | facts richer than `PostedTransaction` |
| `Contracts\TransactionCodec` | storing those facts in a shape you own |
| `Contracts\TransactionTypePackage` and `TransactionTypeRegistry::registerPackage()` | a library's types, codec and retired types |
| `TransactionTypeRegistry::registerApplication()` | an application's `x_` types |
| EventSauce's `SnapshotRepository` | keeping [snapshots](guide.md#snapshots) of long ledgers |
| `Infra\LedgerPayloadSerializer` | a [registry for each ledger](#a-registry-for-each-ledger) |
| `Contracts\Provenance` | recording what produced a fact, with your own type names or backed enum |
| `LedgerEventNames::under()`, `LedgerIdentifierNames::under()`, `LedgerAggregateRootNames::under()` | stored names under your prefix |
| `Contracts\LedgerAggregateRoot` | type hints where you post facts and entries, or close periods. Don't implement it: the checks are in `Infra\Ledger` |
| `JournalEntry::of()`, `JournalLine`, `JournalSource`, `AccountReference`, `AccountType`, `AccountCode::dimensioned()`, `AccountPair`, `Direction` | your chart and posting rules |
| `UnsupportedTransactionType` (not final) | refusals of your own, such as a type your chart cannot post |
| `Shared\Identifier`, `Shared\AggregateRootIdentifier`, `Shared\PayloadValues` | ids and payloads of your own aggregates |
| `Testing\Scenario\AggregateScenario` | testing aggregates, see [Testing](testing.md) |
