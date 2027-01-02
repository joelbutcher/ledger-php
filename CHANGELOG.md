# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). What you store is
frozen from `v0.1.0`; [docs/stability.md](docs/stability.md#frozen-from-v010) has the full
list. The PHP API may still break between the betas, and every break is listed here with an
upgrade note. From `v1.0.0` the package follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Each release's notes are written once, in its GitHub release, and added here automatically when the
release is published.

## [Unreleased](https://github.com/joelbutcher/ledger-php/compare/v0.11.0...HEAD)

## [v0.11.0](https://github.com/joelbutcher/ledger-php/compare/v0.10.0...v0.11.0) - 2027-01-02

Refusals that used to throw a plain `InvalidArgumentException` or `LogicException` now throw Psl's `InvariantViolationException`. **This can break code that catches them by class.**

### Changed

- **Breaking:** every guard that threw a plain `InvalidArgumentException` or `LogicException` now uses `Psl\invariant()`, and throws `Psl\Exception\InvariantViolationException`. That class is a `RuntimeException`; the old ones were not. Every message is unchanged.
- The ledger's own exceptions, such as `SourceAlreadyPosted`, `EntryAlreadyReversed`, `UnbalancedJournalEntry` and `UnsupportedTransactionType`, are thrown as before.

### Upgrade note

- Replace `catch (InvalidArgumentException)` or `catch (LogicException)` around a ledger call, or around a ledger value such as `AccountReference`, `JournalSource` or `Provenance`, with `catch (InvariantViolationException)`. To catch every refusal, catch `InvariantViolationException|LogicException`.
- **If you retry on `RuntimeException`, exclude `InvariantViolationException`.** The same call fails the same way every time.
- In tests, change the class you pass to `thenFailsWith()` or `expectException()`.

No stored format changes.

### What's Changed

* Guard with Psl\\invariant instead of if and throw by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/44

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.10.0...v0.11.0

## [v0.10.0](https://github.com/joelbutcher/ledger-php/compare/v0.9.0...v0.10.0) - 2026-12-31

A long ledger can now be loaded from a snapshot, instead of replaying its whole stream before each posting. ([#18](https://github.com/joelbutcher/ledger-php/issues/18))

### Added

- `EventSourcedLedgerRepository` takes an optional EventSauce `SnapshotRepository` as `snapshots`. Call `storeSnapshot($id)` now and then, and `retrieve()` replays only the events that came after. See [Snapshots](https://github.com/joelbutcher/ledger-php/blob/main/docs/guide.md#snapshots).

### Documentation

- The guide's retry loop waits for a short random time before it tries again.

### Upgrade note

None. Without a snapshot repository a ledger loads as before, and no stored format changes.

### What's Changed

* Load a long ledger from a snapshot by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/42

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.9.0...v0.10.0

## [v0.9.0](https://github.com/joelbutcher/ledger-php/compare/v0.8.0...v0.9.0) - 2026-12-31

A ledger can now have a registry of transaction types of its own. ([#20](https://github.com/joelbutcher/ledger-php/issues/20))

### Added

- `EventSourcedLedgerRepository` and `Ledger::open()` take an optional registry as `types`, and the new `LedgerPayloadSerializer` stores transactions through one. Pass the same registry to each. See [A registry for each ledger](https://github.com/joelbutcher/ledger-php/blob/main/docs/extending.md#a-registry-for-each-ledger).

### Upgrade note

None. Without a registry of its own a ledger uses the global one, as before, and no stored format changes.

### What's Changed

* Let each ledger have its own registry of transaction types by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/41

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.8.0...v0.9.0

## [v0.8.0](https://github.com/joelbutcher/ledger-php/compare/v0.7.0...v0.8.0) - 2026-12-31

A ledger can now reverse an entry for you, and won't undo the same one twice. ([#19](https://github.com/joelbutcher/ledger-php/issues/19))

### Added

- `$ledger->reverse($original, $source, $occurredAt)` posts the mirror image of an entry. It refuses an entry the ledger never posted (`EntryNotPosted`), one already undone (`EntryAlreadyReversed`) and one already corrected in part (`EntryPartlyCorrected`). See [Correcting a mistake](https://github.com/joelbutcher/ledger-php/blob/main/docs/guide.md#correcting-a-mistake).

### Upgrade note

None. `recordEntry()` works as before, and no stored format changes. For a full reversal, use `reverse()` in place of `reversedAs()` followed by `recordEntry()`.

### What's Changed

* Document the recording time and the payload serializer by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/38
* Check for every Symfony package, not only the framework bundle by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/39
* Add a reverse() command that undoes an entry only once by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/40

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.7.0...v0.8.0

## [v0.7.0](https://github.com/joelbutcher/ledger-php/compare/v0.6.2...v0.7.0) - 2026-12-31

You can now list your transaction types as a backed enum. ([#21](https://github.com/joelbutcher/ledger-php/issues/21))

### Added

- Each case of an enum that implements `TransactionType` is a type of its own, so `TransactionTypeRegistry::registerApplication($codec, ...LeasePayment::cases())` works. It used to fail with "registered more than once". See [Your own transaction types](https://github.com/joelbutcher/ledger-php/blob/main/docs/extending.md#your-own-transaction-types).

### Upgrade note

None. Types that are classes work as before, and no stored format changes.

### What's Changed

* Let the cases of an enum be transaction types by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/37

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.6.2...v0.7.0

## [v0.6.2](https://github.com/joelbutcher/ledger-php/compare/v0.6.1...v0.6.2) - 2026-12-31

Money in a custom Brick context is now refused with the ledger's own exception, which names the amount. ([#23](https://github.com/joelbutcher/ledger-php/issues/23))

### Fixed

- An amount rounded for cash, or held to extra decimal places, is refused with a `LogicException` when it is posted. It used to fail in `JournalEntry::of()` with an exception of Brick's own.
- A transaction whose `amountPerSide()` is in another currency than its `money()` is refused with a `LogicException` as well.

### Upgrade note

If you catch Brick's `ContextMismatchException` around `JournalEntry::of()`, catch `LogicException` from `recordEntry()` or `recordTransaction()` instead. No posting that was accepted is now refused, and no stored format changes.

### What's Changed

* Refuse money in a custom context with the ledger's own exception by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/36

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.6.1...v0.6.2

## [v0.6.1](https://github.com/joelbutcher/ledger-php/compare/v0.6.0...v0.6.1) - 2026-12-31

The docs now list every class that semantic versioning will cover from `v1.0.0`. ([#24](https://github.com/joelbutcher/ledger-php/issues/24))

### Changed

- `LedgerPolicy`, `LedgerPostingRules` and `EntryFingerprint` are marked `@internal`.
- `LedgerAggregateRoot` is for type hints, not for you to implement. A minor version may add a method to it.

### Added

- [The PHP API](https://github.com/joelbutcher/ledger-php/blob/main/docs/stability.md#the-php-api) lists every public class.

### Upgrade note

No behaviour changes. If you call one of the three internal classes, stop before `v1.0.0`: they may change in any release.

### What's Changed

* Say which classes are public API by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/35

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.6.0...v0.6.1

## [v0.6.0](https://github.com/joelbutcher/ledger-php/compare/v0.5.0...v0.6.0) - 2026-12-31

Two different accounts can no longer be given the same code by accident. ([#22](https://github.com/joelbutcher/ledger-php/issues/22))

### Fixed

- `AccountCode::dimensioned()` refuses a role that contains a colon. `('receivable', 'eu:acme')` and `('receivable:eu', 'acme')` used to give the same code, so the two would have shared a balance.

### Upgrade note

`AccountCode::dimensioned()` throws `InvalidArgumentException` when the role contains a colon. If you already use such a role, move the split and the code stays the same: `dimensioned('receivable:eu', 'acme')` becomes `dimensioned('receivable', 'eu:acme')`.

Codes already stored still load. No stored format changes.

### What's Changed

* Test every check AggregateScenario makes, and gate all of src by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/32
* Close the gaps in what the gate checks by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/33
* Refuse a colon in an account role by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/34

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.5.0...v0.6.0

## [v0.5.0](https://github.com/joelbutcher/ledger-php/compare/v0.4.0...v0.5.0) - 2026-12-30

You can now test your own event store against what the ledger needs from it, and the guide lists every guarantee it relies on. ([#15](https://github.com/joelbutcher/ledger-php/issues/15))

### Added

- `Testing\Storage\MessageRepositoryTestCase`, a PHPUnit test case to extend for your store. It fails if the store accepts a version twice, keeps part of a refused save, reads events back changed or out of order, or mixes two streams. See [Your event store](https://github.com/joelbutcher/ledger-php/blob/main/docs/testing.md#your-event-store).

### Changed

- The guide adds two rules for an event store: save all of a posting or none of it, and read a stream back in version order.
- The guide explains how a projection can miss a posting for good when the dispatcher fails after the save, and gives three ways to prevent it.

### Upgrade note

None. If your projections are fed by a dispatcher that runs after the save, read [Keeping projections complete](https://github.com/joelbutcher/ledger-php/blob/main/docs/guide.md#keeping-projections-complete).

### What's Changed

* Say what the event store must guarantee, and ship tests for it by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/31

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.4.0...v0.5.0

## [v0.4.0](https://github.com/joelbutcher/ledger-php/compare/v0.3.4...v0.4.0) - 2026-12-30

Books that hold a withdrawn currency, such as the Croatian kuna, can now be loaded on every supported version of `brick/money`. ([#14](https://github.com/joelbutcher/ledger-php/issues/14))

### Changed

- The minimum `brick/money` is 0.11.2. Version 0.10.3 lacks 48 currencies that later versions know, and a ledger holding one of them couldn't be loaded with it.

### Upgrade note

`brick/money` 0.10 is no longer supported. Update to 0.11.2 or later before you update the ledger.

No PHP signature or stored format changes.

### What's Changed

* Require a brick/money that knows every currency by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/30

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.3.4...v0.4.0

## [v0.3.4](https://github.com/joelbutcher/ledger-php/compare/v0.3.3...v0.3.4) - 2026-12-30

A posting already in the books is now always reported as a repeat. A message redelivered after its transaction type was retired used to fail with another exception, so a queue would retry it forever. ([#13](https://github.com/joelbutcher/ledger-php/issues/13))

### Fixed

- `recordTransaction()` and `recordEntry()` check the source before any rule about what may be recorded today.
- An account of the wrong type throws even when the entry's period is closed. The closed period used to hide the mistake.
- A transaction whose codec leaves out part of what its entry posts, such as a fee, is refused. It used to read back with a smaller amount than its entry.

### Upgrade note

The outcome changes in these cases:

- A transaction already in the books whose type has been retired throws `SourceAlreadyPosted`, not `UnsupportedTransactionType`.
- An entry in a closed period that uses an open account with another type throws a `LogicException`, instead of returning `Err(ClosedAccountingPeriod)`.
- A transaction whose codec doesn't store part of `amountPerSide()` throws a `LogicException`.

No stored format changes.

### What's Changed

* Report a posting in the books as a repeat, whatever has changed since by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/29

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.3.3...v0.3.4

## [v0.3.3](https://github.com/joelbutcher/ledger-php/compare/v0.3.2...v0.3.3) - 2026-12-30

What the ledger stores is now exactly what it checked. A fact of your own class could be changed between recording and saving, and the changed amount was stored beside a correct entry. ([#12](https://github.com/joelbutcher/ledger-php/issues/12))

### Fixed

- `recordTransaction()` records the fact as its codec reads it back, not the object you passed.
- A transaction whose `money()` is zero or negative is refused, whatever class it is. Only `PostedTransaction` checked this before.

### Upgrade note

This only matters if you implement `Contracts\Transaction` yourself:

- A fact with a zero or negative `money()` now throws a `LogicException`. Let the type's direction say which way the money runs. Facts already stored still load.
- The event a ledger releases holds the fact as your codec decodes it, so don't compare it with your own object using `===`.

No stored format changes.

### What's Changed

* Record the fact that was checked, not the caller's object by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/28

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.3.2...v0.3.3

## [v0.3.2](https://github.com/joelbutcher/ledger-php/compare/v0.3.1...v0.3.2) - 2026-12-30

The ledger now installs in applications that already use a newer `brick/date-time` or `brick/money`. ([#5](https://github.com/joelbutcher/ledger-php/issues/5))

### Changed

- `brick/date-time` 0.9 and 0.10 are allowed, as well as 0.8.
- `brick/money` 0.12, 0.13 and 0.14 are allowed, as well as 0.10.3, 0.11.2 and 0.15.1. `brick/math` 0.15 to 0.18 are allowed to match.
- Dates in the ledger's messages always show seconds, whichever version is installed: `2026-02-01T00:00:00Z`, not `2026-02-01T00:00Z`.

### Upgrade note

If you match on the text of `ClosedAccountingPeriod::message()`, or of the exception for closing a period twice, whole minutes now show seconds. The `occurredAt` and `closedThrough` properties are the better thing to read.

No stored format changes.

### What's Changed

* Install beside current brick/date-time and brick/money by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/11

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.3.1...v0.3.2

## [v0.3.1](https://github.com/joelbutcher/ledger-php/compare/v0.3.0...v0.3.1) - 2026-12-30

An event can no longer be released without a stored name. One could be added while every check passed, and then fail on the first save. ([#4](https://github.com/joelbutcher/ledger-php/issues/4))

### Added

- `LedgerEventNames::EVENTS`, one typed list of every event and the last part of its stored name. The aggregate's only recording method takes its type from this list, so PHPStan rejects recording an event it lacks.
- `LedgerClassNames::inflector()` takes the names of your own classes as an optional second argument. It refuses a class or a name used twice. A class can have several names: the first is written and all are read.

### Upgrade note

None. Every stored name is unchanged. If you merge `LedgerClassNames::map()` into a map of your own, consider passing your names to `inflector()` instead: in a merged map, a name used twice silently goes to the last class.

### What's Changed

* Refuse an event that has no stored name by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/10

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.3.0...v0.3.1

## [v0.3.0](https://github.com/joelbutcher/ledger-php/compare/v0.2.0...v0.3.0) - 2026-12-30

A ledger can no longer be stored under PHP class names by accident. EventSauce makes a stored name from the PHP class wherever it is given no inflector, without an error, and what is stored can't be renamed. ([#3](https://github.com/joelbutcher/ledger-php/issues/3))

### Added

- `Infra\EventSourcedLedgerRepository`, the first implementation of `Contracts\LedgerRepository`. It **requires** the inflector, passes it everywhere the ledger needs it, and refuses one that doesn't give every ledger class its ledger name, before anything is saved. It also takes an optional message dispatcher and a decorator for headers of your own.
- `LedgerClassNames::assertNamedBy()`, the same check on its own. Call it from a test if you build the inflector from your own map: it fails when a new version adds a class your map lacks.

### Changed

- The guide, README and examples use the new repository.
- `LedgerRepository::retrieve()` declares that it returns a `LedgerAggregateRoot`.

### Upgrade note

Recommended: replace `EventSourcedAggregateRootRepository` with `EventSourcedLedgerRepository`. What it stores is the same. Keep giving your message serializer the same inflector.

If you implement `LedgerRepository` yourself, declare `retrieve(): LedgerAggregateRoot`.

No stored format changes.

### What's Changed

* Refuse to store a ledger under PHP class names by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/9

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.2.0...v0.3.0

## [v0.2.0](https://github.com/joelbutcher/ledger-php/compare/v0.1.2...v0.2.0) - 2026-12-30

`SourceAlreadyPosted` now means one thing: the posting is in the stored books, so a redelivered message is safe to acknowledge. It was also thrown in two cases where the posting had been lost. ([#2](https://github.com/joelbutcher/ledger-php/issues/2))

### Added

- `SourcePostedDifferently`: the source already posted different money, meaning other accounts, sides or amounts, or a reversal of another entry. A different date alone is still a repeat.
- `LedgerNotReloaded`: this same ledger object recorded the source, so it can't tell whether it was saved. Load the ledger again and repeat the posting.

### Changed

- To compare postings, a ledger keeps a short digest of each one. It is worked out while loading and never stored. At 100,000 entries, loading took about 0.3 s longer and kept 6.5 MB more memory.

### Upgrade note

- A `catch (SourceAlreadyPosted)` no longer catches the two cases above. Let them fail the message, or catch `LedgerNotReloaded` and repeat the posting on a freshly loaded ledger.
- If you record several postings on one ledger object before saving, a source repeated within that batch now throws `LedgerNotReloaded`, not `SourceAlreadyPosted`.
- `LedgerPolicy::assertCanRecordTransaction()` and `assertCanRecordEntry()` take the posted fingerprint and whether this object recorded it, in place of one boolean. This only matters if you call the policy yourself.

No stored format changes.

### What's Changed

* Test that ignoring a refused posting warns by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/7
* Tell a stored posting apart from one that only looks stored by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/8

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.1.2...v0.2.0

## [v0.1.2](https://github.com/joelbutcher/ledger-php/compare/v0.1.1...v0.1.2) - 2026-12-30

### Fixed

- Ignoring the result of `recordTransaction()` or `recordEntry()` is now reported. An `Err` means nothing was recorded, so ignoring it lost the posting without a trace. Both methods are marked `#[\NoDiscard]`: PHP 8.5 and later warn at run time, and PHPStan reports it on every version. ([#1](https://github.com/joelbutcher/ledger-php/issues/1))
- The guide's "Correcting a mistake" example handles the refusal. It used to ignore it.

### Upgrade note

If your code ignores the result of either method, PHP 8.5 and later now raise a warning there, and PHPStan reports an error. Handle the `Err`, or call `->expect('…')` if the books can't be closed.

No PHP signature or stored format changes.

### What's Changed

* Report a posting whose result is ignored by @joelbutcher in https://github.com/joelbutcher/ledger-php/pull/6

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.1.1...v0.1.2

## [v0.1.1](https://github.com/joelbutcher/ledger-php/compare/v0.1.0...v0.1.1) - 2026-12-26

### Fixed

- The ledger now installs alongside `brick/math` 1.0, which new Laravel applications lock. It accepts
  `brick/money` `^0.15.1` and `brick/math` `^1.0` as well as the versions it already supported.

No PHP API or stored format changes.

**Full Changelog**: https://github.com/joelbutcher/ledger-php/compare/v0.1.0...v0.1.1

## v0.1.0 - 2026-12-25

The first beta: a pure double-entry ledger, extracted from an existing event-sourced core so that
other packages can build on it.

### Added

- `Infra\Ledger`, the event-sourced ledger aggregate, behind `Contracts\LedgerAggregateRoot`:
  `recordTransaction()`, `recordEntry()` and `closePeriod()`.
- Journal entries that balance per currency (`JournalEntry::of()`, `JournalLine`, `JournalSource`),
  reversal with `reversedAs()`, which stores the source it reverses, and accounts opened on first use with a type they keep
  (`AccountReference`, `AccountType`, `AccountCode::dimensioned()`).
- `SourceAlreadyPosted`, the refusal of a source posted twice, so a consumer can recognise a redelivered
  message.
- Accounting periods: a close that only moves forward, and `Err(ClosedAccountingPeriod)` for an
  entry dated inside it.
- `Contracts\Transaction`, the interface a recorded fact implements, and `PostedTransaction`, the
  ledger's own implementation, stored by `PostedTransactionCodec`.
- `Contracts\Provenance`, an open `{type, reference}` pair recording what produced a fact.
- `Core\TransactionTypeRegistry`: transaction-type packages (`TransactionTypePackage`), application
  types under the `x_` prefix, retired types that are still read but never recorded, and a codec per wire
  name (`TransactionCodec`), checked to read back what it writes before anything is recorded.
- Stored names under a prefix you choose: `LedgerEventNames::under()`,
  `LedgerIdentifierNames::under()`, `LedgerAggregateRootNames::under()`, and
  `LedgerClassNames::map()` / `inflector()`.
- `Shared\Identifier`, `Shared\AggregateRootIdentifier`, `Shared\PayloadValues` and the
  `Testing\Scenario\AggregateScenario` test DSL.

**Full Changelog**: https://github.com/joelbutcher/ledger-php/commits/v0.1.0
