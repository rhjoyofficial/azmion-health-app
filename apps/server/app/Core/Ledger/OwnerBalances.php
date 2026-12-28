<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use Illuminate\Support\Facades\DB;

/** Reads what stands on the account of one owner. An account that nobody has opened stands at 0. A plain read: it locks nothing. */
final class OwnerBalances
{
    /** For whoever answers for the data of a person (PersonDataSection::tables()): only the ledger names its tables. */
    public const string TABLE = 'ledger_accounts';

    /** On its normal side: for a wallet or a doctor's money what we owe, for a due what is owed to us. */
    public function of(string $code, string $ownerId): int
    {
        return (int) DB::table('ledger_accounts')->join('ledger_balances', 'ledger_balances.account_id', '=', 'ledger_accounts.id')
            ->where('ledger_accounts.book', ChartOfAccounts::book($code)->value)
            ->where('ledger_accounts.code', $code)
            ->where('ledger_accounts.owner_type', ChartOfAccounts::ownerType($code))
            ->where('ledger_accounts.owner_id', $ownerId)
            ->value('ledger_balances.balance');
    }

    /** @return list<string> the ids of the accounts this owner has, in every book */
    public function accounts(string $ownerType, string $ownerId): array
    {
        return array_values(DB::table(self::TABLE)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->orderBy('id')->pluck('id')->map(strval(...))->all());
    }
}
