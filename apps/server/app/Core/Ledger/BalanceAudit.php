<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use Illuminate\Support\Facades\DB;

/**
 * Proves the cached balances from the lines themselves (spec/02 ledger_balances: the nightly job
 * recomputes and alerts on any difference). Read-only.
 */
final class BalanceAudit
{
    /** @param string|null $connection null = the default connection */
    public function __construct(private readonly ?string $connection = null) {}

    /**
     * Accounts whose cached balance differs from the sum of their lines. Empty = all correct.
     *
     * @return list<array{account_id: string, code: string, cached: int, from_lines: int}>
     */
    public function differences(): array
    {
        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT a.id AS account_id, a.code,
                   coalesce(b.balance, 0) AS cached,
                   coalesce(l.from_lines, 0) AS from_lines
              FROM ledger_accounts a
              LEFT JOIN ledger_balances b ON b.account_id = a.id
              LEFT JOIN (
                    SELECT jl.account_id,
                           sum(CASE WHEN la.type IN ('asset', 'expense')
                                    THEN jl.debit_amount - jl.credit_amount
                                    ELSE jl.credit_amount - jl.debit_amount END)::bigint AS from_lines
                      FROM journal_lines jl
                      JOIN ledger_accounts la ON la.id = jl.account_id
                     GROUP BY jl.account_id
                   ) l ON l.account_id = a.id
             WHERE coalesce(b.balance, 0) <> coalesce(l.from_lines, 0)
             ORDER BY a.code, a.id
            SQL);

        $differences = [];
        foreach ($rows as $row) {
            /** @var object{account_id: string, code: string, cached: int|string, from_lines: int|string} $row */
            $differences[] = [
                'account_id' => $row->account_id,
                'code' => $row->code,
                'cached' => (int) $row->cached,
                'from_lines' => (int) $row->from_lines,
            ];
        }

        return $differences;
    }

    /** Entries whose two sides are not equal. The poster writes none, so each is a row that was changed or lost. */
    public function unequalEntries(): int
    {
        return (int) DB::connection($this->connection)->scalar('SELECT count(*) FROM (SELECT entry_id FROM journal_lines GROUP BY entry_id HAVING sum(debit_amount) <> sum(credit_amount)) wrong');
    }

    /**
     * Debit-side balances minus credit-side balances of one book. Double entry keeps this at 0.
     */
    public function trialBalance(Book $book): int
    {
        $total = DB::connection($this->connection)->selectOne(<<<'SQL'
            SELECT coalesce(sum(CASE WHEN a.type IN ('asset', 'expense') THEN b.balance ELSE -b.balance END), 0)::bigint AS total
              FROM ledger_balances b
              JOIN ledger_accounts a ON a.id = b.account_id
             WHERE a.book = ?
            SQL, [$book->value]);

        /** @var object{total: int} $total */
        return (int) $total->total;
    }
}
