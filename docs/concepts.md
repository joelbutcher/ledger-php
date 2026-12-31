# Concepts

The ledger keeps one set of books as an event-sourced stream. This page explains the few things it
knows about, and draws the line between what the ledger decides and what you decide.

- [Accounts](#accounts)
- [Journal entries](#journal-entries)
- [Transactions](#transactions)
- [Transaction types and the registry](#transaction-types-and-the-registry)
- [Accounting periods](#accounting-periods)
- [What the ledger decides, and what you decide](#what-the-ledger-decides-and-what-you-decide)
- [Values and exceptions](#values-and-exceptions)
- [Layers](#layers)

## Accounts

An account is a code and a type: `new AccountReference(AccountType::Asset, 'cash')`. There are six
types, `asset`, `liability`, `equity`, `income`, `expense` and `contra_income`. Use `equity` for capital,
retained earnings and the other side of opening balances.

There is no chart to declare up front. The ledger opens an account the first time an entry uses it,
and records that it did (`{prefix}.ledger.account_opened`). From then on the code keeps the type it was
opened with: an entry that uses the same code with another type is refused, because two different
things would otherwise share one name.

A code is a plain string. When one role is split by something, such as a receivable per customer,
`AccountCode::dimensioned('receivable', 'tenant_7')` builds `receivable:tenant_7`, the one format the
ledger uses for that. A role can't contain a colon, so two different pairs never give the same code. Split by an opaque id, never by a name or an email address: codes are
[stored forever](stability.md#keep-personal-data-out).

## Journal entries

A journal entry is a set of lines, each a debit or a credit of a strictly positive amount to one
account. `JournalEntry::of()` refuses an entry whose debits and credits differ in **any** currency
it uses: an entry may move several currencies at once, but each must balance on its own. There is no
tolerance and no rounding allowance.

Every entry has a **source**, which says what it posts, and each source can be posted once:

- `JournalSource::fromTransaction(TransactionId)`: the entry posts a [transaction](#transactions).
- `JournalSource::fromEvent(string $reference)`: the entry posts something that is not a movement of
  money, such as a sale being agreed. The reference is yours; make it stable, so a redelivered message
  produces the same source and is refused rather than posted twice.

Entries are never edited. A mistake is put right with `reverse()`, which posts every line on the
other side under a new source and stores which entry it reverses. Only one reversal of an entry can stand.

## Transactions

A transaction is a fact: money moved, of a known type, at a known time. It is recorded **beside** the
journal entry that posts it, in one step, so the books can never hold one without the other.

`Contracts\Transaction` is the interface: `id()`, `type()`, `money()`, `occurredAt()` and
`amountPerSide()`. The amount is always positive; the type says which way it runs. The ledger checks
that the entry belongs to the transaction: same source, same time, only its currency, and lines that
move `amountPerSide()` on each side. `amountPerSide()` is usually `money()`; a fact whose entry also
moves an amount on top, such as a fee owed to someone else, returns the larger total.

`Contracts\PostedTransaction` is the ledger's own implementation: an id, a type, an amount, a
`Provenance` and a time. `Provenance` records what produced the fact, as an open
`{type, reference}` pair: `new Provenance('lease', 'lease-7')`. Its type is any lower_snake_case
name, or a backed enum of your own.

When you need a richer fact, implement `Transaction` on your own class and give the registry a codec
that stores it. See [Extending](extending.md#a-transaction-codec).

## Transaction types and the registry

A transaction type is a small object with two methods: `wireName()`, the name stored with every
transaction of that type, and `direction()`, `Forward` or `Reverse`. `Direction::orient()` turns an
`AccountPair` the right way round, which is all most posting rules need.

The ledger ships no types. Every type it stores must be registered with
`TransactionTypeRegistry`, because replay reads the stored name back into the type, and a name can
only ever mean one thing:

- a library registers its types as a **package**, with a name, the codec that stores them, and the
  types it has retired;
- an application registers its own types under the `x_` prefix, which no package may use;
- a retired type can no longer be recorded, but its stored facts are still read, and its name can never
  be registered again, by anyone;
- every name is lower_snake_case.

[Extending](extending.md#registering-a-transaction-type-package) shows both registrations.

## Accounting periods

Closing a period signs its books off. `closePeriod(new AccountingPeriod('2026-01', $closesAt))` moves
the close boundary forward to `$closesAt`. After that the ledger refuses any entry dated before the
boundary, so the figures the period closed with stay the same however often the stream is replayed.

A close only moves forward, and closing does not stop the ledger: entries dated after the boundary are
accepted as usual. Which open period a late fact belongs in is an accounting judgement, so the ledger
refuses it rather than guessing.

## What the ledger decides, and what you decide

| The ledger decides | You decide |
|---|---|
| that every entry balances per currency | which accounts an entry uses (your chart and posting rules) |
| that an account keeps its type | which accounts exist and what they are called |
| that a source is posted once | what a source reference is |
| that a transaction's entry matches it | which transaction types exist, and how they post |
| that nothing is dated inside a closed period | when to close a period, and where a late fact goes |
| that a stored type name means one thing forever | the prefix your stored names live under |

## Values and exceptions

The ledger returns a value for the one outcome a caller is expected to handle, and throws for
everything else:

- An entry dated inside a closed period is an everyday outcome. `recordTransaction()` and
  `recordEntry()` return `Result<JournalSource, ClosedAccountingPeriod>`; on `Err`, nothing was
  recorded.
- An unbalanced entry, a second post of the same source, a type that changes, an unregistered
  transaction type: each of these is a bug in the code that called the ledger, so it throws. The fix
  is a code change, not a retry.

The [guide](guide.md#what-it-refuses) lists every refusal.

## Layers

The source is split into four namespaces, each allowed to import only those before it:

| Namespace | Holds |
|---|---|
| `Contracts` | ids, value types, enums and interfaces |
| `Core` | events, pure policies, name maps, payload helpers, the registry and `PostedTransactionCodec` |
| `Infra` | the EventSauce aggregate root `Ledger`, and the combined name maps |
| `Testing` | the `AggregateScenario` test DSL |

The ledger aggregate is thin: each method asks a pure policy in `Core` whether the change is allowed,
and only then records events.
