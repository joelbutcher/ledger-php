# Contributing

Thanks for helping. This page has the rules; [AGENTS.md](AGENTS.md) has every command and the
architecture in more detail.

## Issue first

Pull requests are welcome, but unsolicited pull requests without a related issue and discussion may be
closed. Open an issue first, describe the change, and wait for it to be agreed before you write the
code. Link the issue from your pull request.

**Search before you file.** Check [open and closed issues](https://github.com/joelbutcher/ledger-php/issues?q=is%3Aissue)
and [pull requests](https://github.com/joelbutcher/ledger-php/pulls?q=is%3Apr) first. A duplicate
issue or pull request is closed with a link to the original; add what you know there instead.

The ledger is small on purpose. A feature request that adds a domain concept (a chart of accounts,
a kind of transaction, a posting rule) belongs in the package that needs it, built on the
[extension points](docs/extending.md), not in the ledger.

## Setup

You need PHP 8.4, 8.5 or 8.6, Composer, and a coverage driver: [Xdebug](https://xdebug.org/docs/install) or
[PCOV](https://github.com/krakjoe/pcov). Without one, `composer test:unit` and `composer test:mutation`
fail with "No code coverage driver available".

```bash
git clone https://github.com/joelbutcher/ledger-php.git
cd ledger-php
composer install
php -m | grep -iE 'xdebug|pcov'     # should print the driver you installed
```

## The gate

Every change must pass the full gate locally before you open a pull request:

```bash
composer before-stopping
```

It runs, in order: format check, lint, PHPStan at level max, the unit suite at 100% line coverage,
Behat `--strict`, the layering and event rules, and Infection at 100% MSI and 100% covered MSI. Coverage and
Infection measure all of `src/`. None of these is advisory, and CI runs the same gates.

## Pull requests

- **CI is the proof.** Every gate runs in CI on your pull request, and it is merged only when every
  required check is green. Run the full gate locally first so CI has nothing to find, but don't paste
  its output into the description. The pull request template has the checklist.
- **One concern per pull request.** Describe the behaviour change, and add an upgrade note for anything
  that breaks the PHP API. The description becomes the release notes.
- **Pull requests are squash-merged.** Keep the title readable as a changelog entry.

## Frozen stored strings

Never change anything the ledger writes into storage: the stored-name templates, enum values, payload
keys, the `PayloadValues` shapes, the `PostedTransactionCodec` shape or the registry's naming rules.
Someone else's event store already holds them. [Stability](docs/stability.md) has the full list, and
`tests/Contract/FrozenFormatsTest.php` pins it.

## Fictional names only

Examples, fixtures, tests and docs use made-up names (`acme`, `tenant_7`). Never name real companies,
products or people, even in a comment.

## Reporting a security issue

Do not open a public issue. Follow [SECURITY.md](SECURITY.md).
