<?php

declare(strict_types=1);

namespace App\Core\Ledger;

/**
 * ledger_accounts.type. A balance is stored positive on the account's normal side (spec/02 ledger_balances):
 * assets and expenses grow with debits, the rest with credits.
 */
enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Equity = 'equity';
    case Revenue = 'revenue';
    case Expense = 'expense';

    public function growsWithDebit(): bool
    {
        return $this === self::Asset || $this === self::Expense;
    }

    /** The change a line makes to a balance kept on this account's normal side. */
    public function balanceChange(int $debit, int $credit): int
    {
        return $this->growsWithDebit() ? $debit - $credit : $credit - $debit;
    }
}
