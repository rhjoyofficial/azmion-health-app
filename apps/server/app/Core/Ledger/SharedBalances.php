<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use Illuminate\Support\Facades\DB;

/** Reads what stands on an account that belongs to nobody in particular. A plain read: it locks nothing. */
final readonly class SharedBalances
{
    public function __construct(private LedgerAccounts $accounts) {}

    /** On its normal side: for refunds owed what we owe, for the clearing account what is owed to us. */
    public function of(string $code): int
    {
        return (int) DB::table('ledger_balances')->where('account_id', $this->accounts->shared($code))->value('balance');
    }
}
