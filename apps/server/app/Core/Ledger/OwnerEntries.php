<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Reads what single entries put on the account of one owner. A plain read: it locks nothing. */
final class OwnerEntries
{
    /**
     * On its normal side, as the balance itself: a due that was opened is above 0, one that was taken off is below.
     *
     * @param  list<string>  $entryIds
     * @return array<string, int> entry id => taka; an entry that does not touch the account is not in it
     */
    public function on(string $code, string $ownerId, array $entryIds): array
    {
        $ownerType = ChartOfAccounts::ownerType($code) ?? throw new InvalidArgumentException("{$code} belongs to nobody in particular.");
        if ($entryIds === []) {
            return [];
        }

        $type = ChartOfAccounts::type($code);
        $put = [];
        foreach (DB::table('journal_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')
            ->whereIn('journal_lines.entry_id', $entryIds)
            ->where('ledger_accounts.book', ChartOfAccounts::book($code)->value)
            ->where('ledger_accounts.code', $code)
            ->where('ledger_accounts.owner_type', $ownerType)
            ->where('ledger_accounts.owner_id', $ownerId)
            ->groupBy('journal_lines.entry_id')->orderBy('journal_lines.entry_id')
            ->selectRaw('journal_lines.entry_id, sum(journal_lines.debit_amount) AS debit, sum(journal_lines.credit_amount) AS credit')->get() as $line) {
            $put[$line->entry_id] = $type->balanceChange((int) $line->debit, (int) $line->credit);
        }

        return $put;
    }
}
