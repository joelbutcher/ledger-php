<?php

declare(strict_types=1);

namespace JoelButcher\Ledger\Contracts;

/**
 * The classification of a ledger account. Backing values are permanent wire
 * identifiers stored in serialized journal-entry payloads, so a case may be
 * added but never renamed.
 *
 * `ContraIncome` covers accounts that reduce income (returns, write-downs,
 * discounts given after the fact); it is modelled distinctly from `Expense` so
 * income-net-of-reductions reporting falls out of the chart without inference.
 *
 * `Equity` is what the owners have put in or left in: capital, retained earnings
 * and the other side of opening balances.
 */
enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Income = 'income';
    case Expense = 'expense';
    case ContraIncome = 'contra_income';
    case Equity = 'equity';
}
