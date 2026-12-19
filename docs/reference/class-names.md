# Class names

EventSauce stores the type of each aggregate-root id and the aggregate root itself by name. The ledger
builds these names from the prefix you choose (`{prefix}` below):
`LedgerIdentifierNames::under($prefix)` and `LedgerAggregateRootNames::under($prefix)`, or both at once,
with the event names, through `LedgerClassNames::map($prefix)`.

These names are frozen. See [Stability](../stability.md).

| Stored name | Class | Kind |
|---|---|---|
| `{prefix}.ledger_id` | `LedgerId` | id type |
| `{prefix}.ledger` | `Ledger` | aggregate root |

`TransactionId` has no stored type name: it is stored only as a string value.
`tests/Examples/ClassNameCatalogueTest.php` checks this table against the code.
