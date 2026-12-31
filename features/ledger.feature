Feature: Double-entry ledger
  The ledger keeps a set of books as a stream of facts. Every journal entry
  debits one or more accounts and credits others by the same amount, in each
  currency it uses, so the books always balance. Entries are never edited: a
  mistake is put right by posting the opposite entry. Once a period's books are
  closed, nothing dated inside it is accepted, so the figures it was closed with
  stay the same however often they are rebuilt.

  The examples below date entries 15 June 2025 unless they say otherwise.

  Scenario: An entry that does not balance is refused
    Given an empty ledger
    When an entry "adjustment-1" is posted with these lines:
      | side   | account    | type   | amount | currency |
      | debit  | cash       | asset  | 100.00 | GBP      |
      | credit | sales      | income | 90.00  | GBP      |
    Then the ledger refuses the entry with "Journal entry does not balance to zero for currency GBP: debits minus credits is GBP 10.00."
    And the ledger now holds 0 transactions and 0 journal entries

  Scenario: Each currency in an entry balances on its own
    An entry may move several currencies at once, but the debits and credits of
    each currency must match. Matching totals across currencies mean nothing.

    Given an empty ledger
    When an entry "exchange-1" is posted with these lines:
      | side   | account   | type    | amount | currency |
      | debit  | cash:eur  | asset   | 117.00 | EUR      |
      | credit | exchange  | income  | 117.00 | EUR      |
      | debit  | exchange  | income  | 100.00 | GBP      |
      | credit | cash:gbp  | asset   | 100.00 | GBP      |
    Then the entry debits "cash:eur" with "117.00" EUR
    And the entry credits "cash:gbp" with "100.00" GBP
    And the entry has exactly 4 lines
    And the ledger now holds 0 transactions and 1 journal entry

  Scenario: An entry whose currencies only balance together is refused
    Given an empty ledger
    When an entry "exchange-2" is posted with these lines:
      | side   | account   | type   | amount | currency |
      | debit  | cash:eur  | asset  | 100.00 | EUR      |
      | credit | cash:gbp  | asset  | 100.00 | GBP      |
    Then the ledger refuses the entry with "Journal entry does not balance to zero for currency EUR: debits minus credits is EUR 100.00."
    And the ledger now holds 0 transactions and 0 journal entries

  Scenario: A recorded transaction is kept beside the entry that posts it
    Given an empty ledger
    When a transfer "txn-1" of "42.00" GBP is recorded
    Then the entry debits "cash" with "42.00" GBP
    And the entry credits "receivable:acme" with "42.00" GBP
    And the entry points back to transaction "txn-1"
    And the ledger now holds 1 transaction and 1 journal entry

  Scenario: Reversing an entry posts the same lines the other way round
    Given an empty ledger
    When a sale "sale-1" is posted for "120.00" GBP
    And that entry is reversed
    Then the entry credits "receivable" with "120.00" GBP
    And the entry debits "sales" with "120.00" GBP
    And the entry has exactly 2 lines
    And the entry names "sale-1" as the entry it reverses
    And the ledger now holds 0 transactions and 2 journal entries

  Scenario: A reversed entry cannot be reversed again
    A sale can be both refunded and cancelled. Each is a reason to reverse it,
    but reversing it twice would leave the books owing the customer money.

    Given an empty ledger
    When a sale "sale-3" is posted for "120.00" GBP
    And sale "sale-3" for "120.00" GBP is reversed as "refund-1"
    And sale "sale-3" for "120.00" GBP is reversed as "cancellation-1"
    Then the ledger refuses the entry with "The entry for source event:sale-3 is already reversed by event:refund-1."
    And the ledger now holds 0 transactions and 2 journal entries

  Scenario: An entry the ledger never posted cannot be reversed
    Given an empty ledger
    When sale "sale-4" for "120.00" GBP is reversed as "refund-2"
    Then the ledger refuses the entry with "Source event:sale-4 has posted nothing in this ledger, so there is no entry to reverse."
    And the ledger now holds 0 transactions and 0 journal entries

  Scenario: A reversal dated in a closed period is refused
    Reversing is how a wrong entry is put right, but the reversal has its own
    date. If that date falls in a period whose books are closed, the ledger
    refuses it like any other late entry.

    Given an empty ledger
    When a sale "sale-2" is posted for "120.00" GBP
    And the books for "2026-01" are closed at the start of "2026-02-01"
    And that entry is reversed
    Then the ledger refuses the entry with "The ledger is closed through 2026-02-01T00:00:00Z and cannot accept an entry dated 2025-06-15T15:15:00Z."
    And the ledger now holds 0 transactions and 1 journal entry

  Scenario: Closed books do not accept a late entry
    A late entry belongs in a period that is still open. Choosing which one is
    a judgement for whoever keeps the books, so the ledger refuses rather than
    guessing.

    Given an empty ledger
    When the books for "2026-01" are closed at the start of "2026-02-01"
    And a sale "late" is posted for "90.00" GBP on "2026-01-15"
    Then the ledger refuses the entry with "The ledger is closed through 2026-02-01T00:00:00Z and cannot accept an entry dated 2026-01-15T00:00:00Z."
    And the ledger now holds 0 transactions and 0 journal entries

  Scenario: The ledger keeps taking entries after a period is closed
    Given an empty ledger
    When the books for "2026-01" are closed at the start of "2026-02-01"
    And a sale "next" is posted for "90.00" GBP on "2026-02-15"
    Then the entry debits "receivable" with "90.00" GBP
    And the entry credits "sales" with "90.00" GBP
    And the ledger now holds 0 transactions and 1 journal entry

  Scenario: The same period cannot be closed twice
    Given an empty ledger
    When the books for "2026-01" are closed at the start of "2026-02-01"
    And the books for "2026-01" are closed at the start of "2026-02-01"
    Then the ledger refuses to close the books with "The ledger is already closed through 2026-02-01T00:00:00Z; a close must move forward."

  Scenario: An account cannot change type
    An account keeps the type it was opened with. Calling the same code a
    liability after it was opened as an asset would move money between two
    different things that share a name.

    Given an empty ledger
    When a sale "sale-3" is posted for "50.00" GBP
    And an entry "adjustment-2" is posted with these lines:
      | side   | account    | type      | amount | currency |
      | debit  | sales      | income    | 10.00  | GBP      |
      | credit | receivable | liability | 10.00  | GBP      |
    Then the ledger refuses the entry with "Account receivable is already open as asset and cannot be reclassified as liability."
    And the ledger now holds 0 transactions and 1 journal entry

  Scenario: A ledger saved and loaded again keeps its books
    Given an empty ledger stored as JSON under the prefix "acme"
    When a sale "sale-4" is posted for "75.00" GBP and the ledger is saved
    Then the stored events are named:
      | acme.ledger.account_opened       |
      | acme.ledger.account_opened       |
      | acme.ledger.journal_entry_posted |
    And loading the ledger again refuses to post sale "sale-4" for "75.00" GBP a second time
