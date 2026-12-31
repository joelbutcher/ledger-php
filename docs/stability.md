# Stability

Everything the ledger writes into storage is in somebody's event store the moment it is released, so
none of it ever changes. This page lists all of it. `tests/Contract/FrozenFormatsTest.php` pins every
item, and the build fails if one moves.

The PHP API is a different matter: it may still change between the `0.x` betas, and every change is
listed in the [changelog](../CHANGELOG.md) with an upgrade note.

## Frozen from v0.1.0

The ledger owns the format of these strings. The prefix is yours (see
[Extending](extending.md#stored-names-under-your-prefix)); `{p}` below stands for it.

| What | Value |
|---|---|
| Event names | `{p}.ledger.transaction_recorded`, `{p}.ledger.account_opened`, `{p}.ledger.journal_entry_posted`, `{p}.ledger.accounting_period_closed` |
| Id-type and aggregate-root names | `{p}.ledger_id`, `{p}.ledger` |
| `AccountType` values | `asset`, `liability`, `income`, `expense`, `contra_income`, `equity` |
| `JournalSide` values | `debit`, `credit` |
| `JournalSourceType` values | `transaction`, `event` |
| Account-code dimension format | `{role}:{dimension}` (`AccountCode::dimensioned()`) |
| `AccountOpened` payload | `{"type", "code"}` |
| `JournalEntryPosted` payload | `{"source": {"type", "reference"}, "occurred_at", "lines": [{"account": {"type", "code"}, "amount", "side"}]}`, then `"reverses": {"type", "reference"}` on a reversal only |
| `AccountingPeriodClosed` payload | `{"label", "closes_at"}` |
| `TransactionRecorded` payload | the key `type` holds the wire name and selects the codec; every other key belongs to that codec |
| `Provenance` | `{"type", "reference"}` |
| Money | `{"amount": "<decimal string>", "currency": "<ISO 4217 code>"}` (`PayloadValues::money()`) |
| Instant | `{"second": <int>, "nano": <int>}` (`PayloadValues::instant()`) |
| `PostedTransactionCodec` payload | `{"id", "type", "money", "provenance", "occurred_at"}`, in that order |
| Transaction-type names | `/^[a-z]+(_[a-z]+)*\z/`; the prefix `x_` belongs to applications |
| Stored-name prefix | `/^[a-z][a-z_]*\z/` |

A stored amount is read back through the currency table of `brick/money`. The ledger allows only versions that
know every currency an earlier one could store, withdrawn currencies included, so old books stay readable when
you upgrade.

Payload keys are listed in stored order. Keys hold the values described above: money and instants
through `PayloadValues`, accounts as `{"type", "code"}`.

## The PHP API

From `v1.0.0`, only a major version may break the classes in this list. A class marked `@internal` can change in
any release, so don't use one.

| Namespace | For | Classes |
|---|---|---|
| `Contracts` | Values, enums, interfaces and exceptions | `AccountPair`, `AccountReference`, `AccountType`, `AccountingPeriod`, `ClosedAccountingPeriod`, `Direction`, `EntryAlreadyReversed`, `EntryNotPosted`, `EntryPartlyCorrected`, `JournalEntry`, `JournalLine`, `JournalSide`, `JournalSource`, `JournalSourceType`, `LedgerAggregateRoot`, `LedgerId`, `LedgerNotReloaded`, `LedgerRepository`, `PostedTransaction`, `Provenance`, `SourceAlreadyPosted`, `SourcePostedDifferently`, `Transaction`, `TransactionCodec`, `TransactionId`, `TransactionType`, `TransactionTypePackage`, `UnbalancedJournalEntry`, `UnreadableLedgerSnapshot`, `UnsupportedTransactionType` |
| `Contracts\Shared` | Base classes for ids | `AggregateRootIdentifier`, `Identifier` |
| `Core` | Registering types, encoding payloads and naming what is stored | `AccountCode`, `LedgerEventNames`, `LedgerIdentifierNames`, `LedgerPayload`, `PostedTransactionCodec`, `TransactionTypeRegistry` |
| `Core\Events` | Events | `AccountOpened`, `AccountingPeriodClosed`, `JournalEntryPosted`, `TransactionRecorded` |
| `Core\Shared` | Encoding money and time | `PayloadValues` |
| `Infra` | The ledger and its repository | `EventSourcedLedgerRepository`, `Ledger`, `LedgerAggregateRootNames`, `LedgerClassNames`, `LedgerPayloadSerializer` |
| `Testing\Scenario` | Testing aggregates | `AggregateScenario` |
| `Testing\Storage` | Testing an event store | `MessageRepositoryTestCase` |

`LedgerAggregateRoot` is for type hints, not for you to implement, and a minor version may add a method to it. An
implementation of your own would lose the checks for repeated sources, account types and closed periods, which are
made in `Infra\Ledger`.

You can match on an exception's class, and read its properties. Its message is for people and may be reworded in
any release.

## What is not frozen

A [snapshot's](guide.md#snapshots) state may change in any release. It is a copy that can always be made again, so a
version that can't read an older one ignores it and replays the events. Don't read it yourself, and don't keep it as
a record.

## What you own

The ledger cannot freeze what it does not write:

- **Your prefix.** Choose it once. Every stored name includes it.
- **Your transaction types' wire names.** Once a fact is stored under a name, the name is permanent.
  When you stop using a type, move it to your package's `retired()` rather than deleting it, so its
  stored facts stay readable and no one can ever reuse its name.
- **Your codec's payload shape.** Every key your codec writes is frozen from the first release that
  writes it. Add keys with a default for older payloads; never rename or remove one.
- **Your account codes and provenance types.** They are stored in every entry and fact.

## Keep personal data out

Nothing in the stream is ever edited or deleted, so it is the wrong place for anything you may have to
erase. Use opaque ids, such as `receivable:tenant_7` and `sale:inv-1`, in everything you put there:

- account codes;
- ledger ids, transaction ids and source references;
- provenance references and accounting-period labels;
- every key your own codec writes, free-text notes above all.

Keep names, email addresses and bank details in your own tables, keyed by those ids, where you can delete
them without touching the books.

## Changing the ledger

A change that would alter any string above is not made. A new event gets a new name, a new payload key
gets a default so that older payloads still decode, and an old shape is read for as long as it may be
in a stream.

If you ever need to change the shape of something you own, such as your codec's payload, do it as the
stream is read and leave the stored rows alone. EventSauce calls this
[upcasting](https://eventsauce.io/docs/advanced/upcasting/).

The extraction that created this package changed nothing on this list. The contract suite holds
messages written by the code it was extracted from, with only the stored-name prefix replaced, and
requires the ledger both to write them again and to read them back, byte for byte, headers included:

- a ledger stream covering every account type, a multi-currency entry, a sub-second timestamp, a
  period close and a later entry, and a transaction-backed entry posted on its own;
- three recorded transactions stored through a codec of the extracted-from shape (an external
  reference in the middle of the payload, and a tax breakdown only when there is one): a taxed charge,
  an untaxed fee, and a credit note whose breakdown holds negative tax.
