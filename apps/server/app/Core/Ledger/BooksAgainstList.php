<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use Illuminate\Support\Facades\DB;

/**
 * Lays the balance of an account beside what the lists of a module say it should be, and gives back the accounts where the two differ. A
 * plain read: it locks nothing and repairs nothing. The module writes the query of its list, fixed text and never anything typed.
 *
 * @phpstan-type Wrong array{account_id: string|null, owner_id: string|null, listed: int, books: int}
 */
final class BooksAgainstList
{
    /**
     * An account of its own for each owner. An owner who is on the list and has no account comes back too.
     *
     * @param  string  $list  a query with the columns `owner_id` and `taka`
     * @return list<Wrong>
     */
    public function byOwner(string $code, string $list): array
    {
        return self::wrong(DB::select(<<<SQL
            SELECT a.id AS account_id, coalesce(a.owner_id, l.owner_id) AS owner_id, coalesce(a.balance, 0) AS books, coalesce(l.taka, 0) AS listed
            FROM (SELECT a.id, a.owner_id, b.balance FROM ledger_accounts a LEFT JOIN ledger_balances b ON b.account_id = a.id WHERE a.book = ? AND a.code = ? AND a.owner_type = ?) a
            FULL JOIN ({$list}) l ON l.owner_id = a.owner_id
            WHERE coalesce(a.balance, 0) <> coalesce(l.taka, 0)
            SQL, [ChartOfAccounts::book($code)->value, $code, ChartOfAccounts::ownerType($code)]));
    }

    /**
     * An account that belongs to nobody in particular.
     *
     * @param  string  $sum  one number as SQL
     * @return list<Wrong> one or none
     */
    public function shared(string $code, string $sum): array
    {
        return self::wrong(DB::select(<<<SQL
            SELECT x.* FROM (
                SELECT a.id AS account_id, NULL AS owner_id, coalesce(b.balance, 0) AS books, {$sum} AS listed
                FROM ledger_accounts a LEFT JOIN ledger_balances b ON b.account_id = a.id
                WHERE a.book = ? AND a.code = ? AND a.owner_type IS NULL
            ) x WHERE x.books <> x.listed
            SQL, [ChartOfAccounts::book($code)->value, $code]));
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<Wrong>
     */
    private static function wrong(array $rows): array
    {
        $wrong = [];
        foreach ($rows as $row) {
            /** @var object{account_id: string|null, owner_id: string|null, listed: int|string, books: int|string} $row */
            $wrong[] = ['account_id' => $row->account_id, 'owner_id' => $row->owner_id, 'listed' => (int) $row->listed, 'books' => (int) $row->books];
        }

        return $wrong;
    }
}
