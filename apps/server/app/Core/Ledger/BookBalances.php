<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use Illuminate\Support\Facades\DB;

/**
 * Totals over the cached account balances (ledger_balances) of one book. Read-only, one query.
 *
 *   app(BookBalances::class)->outstanding(Book::RewardTokens); // every reward token held by a user, not yet spent
 */
final class BookBalances
{
    /** The liability accounts whose balance is what the platform still owes, per book. */
    private const array OUTSTANDING = [
        'reward_tokens' => 'T2000-user-tokens',
        'money_bdt' => '2400-token-liability',
    ];

    /**
     * What is still owed on the book's outstanding liability: in tokens on the token book (every user's T2000
     * account), in paisa on the money book (2400, the taka value of unspent tokens). Used by the confirm warning of
     * tokens.per_taka (plan-WP-09 decision 8, spec/08 check 13).
     */
    public function outstanding(Book $book): int
    {
        $total = DB::selectOne(<<<'SQL'
            SELECT coalesce(sum(b.balance), 0)::bigint AS total
              FROM ledger_accounts a
              JOIN ledger_balances b ON b.account_id = a.id
             WHERE a.book = ? AND a.code = ?
            SQL, [$book->value, self::OUTSTANDING[$book->value]]);

        /** @var object{total: int|string} $total */
        return (int) $total->total;
    }
}
