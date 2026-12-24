# Examples

Small, runnable PHP scripts that use the ledger the way an application would. They need no framework
and no database: everything runs in memory.

## Running them

From a clone of the repository:

```bash
composer install
php examples/01-post-a-transaction.php
```

Each script prints a short JSON summary of what happened. Read the script alongside its output: the
comments explain each step.

Every example is also run by the test suite (`tests/Examples/ExampleScriptsTest.php`), which checks its
summary. If an example stops working, or starts showing something different, the build fails.

## The examples

| Script | What it shows | Read with |
|---|---|---|
| [`01-post-a-transaction.php`](01-post-a-transaction.php) | Register a type package, record a transaction beside the entry that posts it, store it under the prefix `acme`, close a period, and see a late entry come back as `Err(ClosedAccountingPeriod)` while an unbalanced entry throws. | [Guide](../docs/guide.md) |
| [`02-register-a-type-package.php`](02-register-a-type-package.php) | A package and an application register their types; the stored payload of a transaction and its replay; an unprefixed application name and a reused retired name refused; a retired type's old facts still read back, and a new one refused. | [Extending](../docs/extending.md) |

## The support directory

[`support/`](support) holds the code the examples share: an in-memory repository wired with the
ledger's stored names, and the fictional `acme/rent` package of transaction types.
