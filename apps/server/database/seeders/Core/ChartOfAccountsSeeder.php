<?php

declare(strict_types=1);

namespace Database\Seeders\Core;

use App\Core\Ledger\ChartOfAccounts;
use App\Core\Ledger\Models\LedgerAccount;
use Illuminate\Database\Seeder;

/**
 * Seeds the shared accounts of the chart (spec/02 section 9), both books. Sub-ledger accounts (wallets,
 * doctors, partners) are opened per owner on first use. Safe to run twice: upsert by (book, code, owner),
 * and only the name is refreshed, so finance's is_active choice is never overwritten.
 */
final class ChartOfAccountsSeeder extends Seeder
{
    public function run(): void
    {
        $rows = [];
        foreach (ChartOfAccounts::codes() as $code) {
            if (ChartOfAccounts::ownerType($code) !== null) {
                continue;
            }

            $rows[] = [
                'book' => ChartOfAccounts::book($code)->value,
                'code' => $code,
                'name' => ChartOfAccounts::name($code),
                'type' => ChartOfAccounts::type($code)->value,
                'owner_type' => null,
                'owner_id' => null,
                'is_active' => ! in_array($code, ChartOfAccounts::SEEDED_INACTIVE, true),
            ];
        }

        LedgerAccount::query()->upsert($rows, ['book', 'code', 'owner_type', 'owner_id'], ['name']);
    }
}
