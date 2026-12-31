# Event names

The ledger records four events. Each is stored under a name built from the prefix you choose
(`{prefix}` below), with `LedgerEventNames::under($prefix)`. With the prefix `acme`,
`{prefix}.ledger.account_opened` is stored as `acme.ledger.account_opened`.

These names are frozen. See [Stability](../stability.md).

| Stored name | Class | Recorded when |
|---|---|---|
| `{prefix}.ledger.account_opened` | `AccountOpened` | an entry first uses an account |
| `{prefix}.ledger.transaction_recorded` | `TransactionRecorded` | `recordTransaction()` succeeds |
| `{prefix}.ledger.journal_entry_posted` | `JournalEntryPosted` | `recordTransaction()`, `recordEntry()` or `reverse()` succeeds |
| `{prefix}.ledger.accounting_period_closed` | `AccountingPeriodClosed` | `closePeriod()` succeeds |

Event classes live in `JoelButcher\Ledger\Core\Events`. `tests/Examples/EventNameCatalogueTest.php`
checks this table against the code.
