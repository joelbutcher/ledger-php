# AGENTS.md

This file guides AI coding agents, and the people using them, when working with code in this repository. It is
written for any agent; `CLAUDE.md` only imports it.

## What this is

`joelbutcher/ledger` is a framework-agnostic, event-sourced double-entry ledger for PHP 8.4 to 8.6 (a library, not an
app), built on EventSauce. It is deliberately minimal: accounts, balanced journal entries, transactions, accounting
periods, and a registry of transaction types. It ships no chart of accounts, no concrete transaction types, no posting
rules, and no HTTP, database, queue or framework code. `docs/concepts.md` explains the model and `docs/extending.md`
the extension points.

## Commands

```bash
composer format / format:check   # mago fmt
composer lint / lint:fix         # mago lint
composer test:types              # phpstan level max (src, tests, examples, features, tools)
composer test:unit               # phpunit with a 100% line-coverage gate (all of src)
composer test:features           # behat --strict
composer test:guard              # layering and event rules (mago guard via tools/run-mago-perimeter.php)
composer test:mutation           # infection over all of src: zero escaped AND zero uncovered mutants
composer before-stopping         # the full gate, in CI order. Must pass before a PR.
```

Running a subset: `composer test:unit` always fails when filtered, because coverage is measured across the
whole run. Iterate with the coverage-free config instead, then finish with the unfiltered run:

```bash
XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.core.xml.dist --filter LedgerPolicyTest
vendor/bin/behat --strict features/ledger.feature:12          # one scenario, by line
XDEBUG_MODE=coverage vendor/bin/infection --threads=4 --filter=src/Core/LedgerPolicy.php
```

A filtered Infection run skips `tools/check-mutation-escapes.php`, so read the escaped count yourself. A real pass
of the full gate prints all of these lines:

```
guard-wrapper: perimeter evaluated across 5 namespaces, all ruled.
guard-wrapper: structural rules evaluated: 1, each refusing a planted violation.
mutation-gate: N mutants, 0 escaped, 0 uncovered.
```

Treat a guard run without both `guard-wrapper:` lines as a failure: when mago's config is missing it skips the checks
and still says "No issues found".

PHPUnit runs in random order with `failOnRisky`/`beStrictAboutOutputDuringTests`, so a test that depends on
order, or a stray `dump()`, fails the build. `@gap`-tagged Behat scenarios describe behaviour the ledger does not
have yet. They are excluded by default and run with `composer test:gaps`.

## Architecture

### Four layers, strictly ordered (enforced by `mago.toml` `[guard.perimeter]`)

- `Contracts`: ids, value types, enums, and the interfaces (`LedgerAggregateRoot`, `Transaction`,
  `TransactionType`, `TransactionCodec`, `TransactionTypePackage`). May import only the allowlist: PHP,
  `Brick\{DateTime,Math,Money}`, `EventSauce\EventSourcing`, `Psl`, `Psr` and `Superscript\Monads`.
- `Core`: events, **pure static policies** (`LedgerPolicy`, `LedgerPostingRules`), the name maps, payload helpers,
  `PostedTransactionCodec` and `TransactionTypeRegistry`. May also import `Contracts`.
- `Infra`: the EventSauce aggregate root `Ledger` and the combined name maps. May also import `Core`.
- `Testing`: the `AggregateScenario` DSL. This ships as production code.

A layer may never import one declared after it. Framework packages are never a dependency, not even in
`require-dev`; core CI fails if one is installed.

The perimeter admits all of PHP, so it can't refuse `PDO`. `tests/Tooling/NoStorageInSourceTest.php` does: `src/` may
name no database or key-value extension. Storage belongs to the consumer's message repository.

### Aggregates guard, policies decide

An aggregate method calls a pure static policy in `Core`, which throws or returns a `Result`, and only then calls
`recordThat()`. **Never throw after `recordThat()`**: the event is applied immediately, so state and version have
already moved. New decision logic goes in the policy, where the mutation gate can test it without doubles.
The one expected refusal, an entry dated inside a closed period, is a value (`Err(ClosedAccountingPeriod)`).
Everything else that can go wrong is a wiring mistake and throws.

### No vocabulary but the ledger's

The ledger is used by packages with vocabularies of their own, and none of it may leak in. Stored names take a
prefix as an argument; the ledger never hard-codes one. `tests/Tooling/NoUpstreamVocabularyTest.php` fails on the
upstream package's name anywhere in `src/`, `tests/`, `features/`, `examples/` or `docs/`, and on a list of its
identifiers in `src/`.

### Stored strings are frozen

Name templates, enum values, payload keys, the `PayloadValues` and `PostedTransactionCodec` shapes and the
registry's naming rules are already in consumers' event stores. Never rename them. Add a new event instead, and
give any new payload key a default so older payloads still decode. See `docs/stability.md`.
`tests/Contract/FrozenFormatsTest.php` pins every one, including a byte-for-byte replay of messages written before
the extraction (`tests/Contract/Fixtures/upstream-ledger-stream.jsonl` and `upstream-transactions.jsonl`). Never
regenerate those fixtures.

Replay rebuilds events through the same constructors that check new input. A stricter rule added to one of them
therefore also applies to facts already stored, and can make existing books unreadable. After `v0.1.0`, put a new rule
in the policy that runs before recording, not in a constructor that replay uses.

A snapshot is not frozen, but it is versioned. Raise `LedgerSnapshotState::VERSION` when its array changes, and also
when `Ledger` would remember something else for the same events, such as a new kind of `EntryFingerprint` or a change
to an `apply*` method. `LedgerSnapshotTest` pins the array, and can't see every change of the second kind.

Registration checklist (the gate fails until each step is done):
- New event → `final` and implementing `SerializablePayload` (`mago guard` refuses it otherwise), `LedgerEventNames::EVENTS` (PHPStan rejects recording an event it lacks), a serialization round trip in `LedgerEventSerializationTest`, a pin in
  `FrozenFormatsTest`, and a row in `docs/reference/event-names.md`.
- Encode every Brick value in a payload through `PayloadValues`.

## Never weaken the gate

The gates are the project's definition of done. If one fails, change the code or the test it is right about, never
the gate:

- Add no suppressions: no `@phpstan-ignore`, `@codeCoverageIgnore`, `@infection-ignore`, `@mago-expect` or
  `@mago-ignore`. The one exception is `@phpstan-ignore argument.type` in a test that passes an invalid argument to
  a guard on purpose.
- Don't edit thresholds or gate configuration: `phpstan*.neon*`, `phpunit*.xml.dist`, `infection.json5`,
  `mago.toml`, `behat.yml.dist`, the `scripts` of `composer.json`, `tools/`, `tests/Tooling/` or `.github/`.
- Don't delete, skip or loosen a test or an assertion to make a gate pass.

If the gate can't pass without one of these, stop and explain why in the pull request instead of working around
it.

## Before you finish

- [ ] Each new event is in `LedgerEventNames::EVENTS`, its serialization test and `FrozenFormatsTest`, and
      `docs/reference/` matches.
- [ ] No stored name or payload key was renamed or removed, and every new payload key has a default.
- [ ] Every new guard has a test asserting its refusal message.
- [ ] The full gate passes: `composer before-stopping`, ending with the `guard-wrapper:` and `mutation-gate:` lines
      above.

## Test suites

- `tests/Unit`: pure Core/Contracts logic and the registry.
- `tests/Contract`: the aggregate against EventSauce, serialization round trips, the frozen formats, every way
  `AggregateScenario` should fail a test, and the ledger's invariants over random postings (`LedgerInvariantsTest`; a
  failure names the seed to run again).
- `tests/Examples`: runs `examples/` and pins `docs/reference/`.
- `tests/Tooling`: the gate wrapper scripts, the vocabulary check and the storage check.
- `features/`: Behat specs in plain language, with contexts in `features/bootstrap/` (global namespace).

Only a test class with `#[CoversClass]` counts towards coverage, and only for the classes it names. Infection runs
just those tests against a mutant, so a `#[CoversNothing]` test never kills one.

`TransactionTypeRegistry::global()` is process-wide. Tests that reach it register the fixtures through
`Tests\Contract\Fixtures\Books::register()`, which is idempotent; tests of registration rules build their own
registry from `TransactionTypeRegistry::empty()`.

## Conventions

- `declare(strict_types=1);` everywhere, one import per line, value objects `final readonly` and validated in the
  constructor, `Psl` functions instead of raw array/string functions (mago lint enforces this). Docblocks explain *why*.
- Guard with `Psl\invariant()`, not `if` and `throw`. Pass values as arguments (`'... "%s"', $value`), never inside the
  message, which is a format string. Use `Psl\invariant_violation()` when the message can only be built after the check
  failed. Throw an exception of the ledger's own only where a caller must tell the case apart.
- Use fictional names only in code, tests, fixtures and docs (`acme`, `tenant_7`). Never use real companies or
  people.
- Don't edit `CHANGELOG.md` by hand after the first release. A workflow copies it from GitHub release notes, which
  come from PR descriptions. PRs are squash-merged, one concern each, link the issue they were agreed in, and carry an
  upgrade note for PHP API breaks (see `.github/PULL_REQUEST_TEMPLATE.md`).
