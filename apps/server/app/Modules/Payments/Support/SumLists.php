<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Ledger\Book;
use App\Core\Ledger\ChartOfAccounts;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\DB;

/**
 * The lists that explain four accounts (plan-WP-13 decision 42), each held against its account in one statement: so both sides are read
 * at one moment, and a payment that comes meanwhile is on both or on none. What comes back is only what does not agree.
 *
 * @phpstan-type Wrong array{account_id: string|null, owner_id: string|null, listed: int, books: int}
 */
final class SumLists
{
    public const string DUES = '1200-patient-dues-receivable';

    public const string WALLET_HELD = '2220-patient-wallet-held';

    public const string SHARES = '2100-doctor-payable-pending';

    public const string OWED_BACK = '2210-refunds-owed';

    private const int WAITS_TOO_LONG_HOURS = 1;

    private const int PAPER_DAYS = 8;

    public function __construct(private readonly Clock $clock) {}

    /** @return list<Wrong> what the patients owe, by the login that owes it */
    public function dues(): array
    {
        return $this->byOwner(self::DUES, "SELECT payer_user_id AS owner_id, sum(owed_taka) AS taka FROM patient_dues WHERE status = 'open' GROUP BY 1");
    }

    /** @return list<Wrong> wallet money of the baskets that are at the bank */
    public function walletHeld(): array
    {
        return $this->byOwner(self::WALLET_HELD, "SELECT payer_user_id AS owner_id, sum(wallet_used_taka) AS taka FROM checkouts WHERE status = 'awaiting_payment' GROUP BY 1");
    }

    /** @return list<Wrong> the shares of the doctors that are not released */
    public function shares(): array
    {
        return $this->byOwner(self::SHARES, 'SELECT doctor_id AS owner_id, sum(share_taka - clawed_back_taka) AS taka FROM doctor_earnings WHERE released_at IS NULL GROUP BY 1');
    }

    /**
     * What we owe back: refunds that were not sent whole, payments held for their risk, and unused money that has no refund row yet.
     *
     * @return list<Wrong>
     */
    public function owedBack(): array
    {
        return self::wrong(DB::select(<<<'SQL'
            SELECT x.* FROM (
                SELECT a.id AS account_id, NULL AS owner_id, coalesce(b.balance, 0) AS books,
                    (SELECT coalesce(sum(r.to_send_taka), 0) FROM refunds r WHERE r.status IN ('requested','approved','initiated'))
                    + (SELECT coalesce(sum(p.amount_taka), 0) FROM payments p WHERE p.status = 'on_hold' AND p.hold_reason = 'risk')
                    + (SELECT coalesce(sum(p.amount_taka), 0) FROM payments p WHERE p.unused_entry_id IS NOT NULL AND p.status = 'paid'
                        AND NOT EXISTS (SELECT 1 FROM refunds r WHERE r.payment_id = p.id)) AS listed
                FROM ledger_accounts a LEFT JOIN ledger_balances b ON b.account_id = a.id
                WHERE a.book = ? AND a.code = ? AND a.owner_type IS NULL
            ) x WHERE x.books <> x.listed
            SQL, [Book::MoneyBdt->value, self::OWED_BACK]));
    }

    /** @return array<string, int> payment id => taka: unused money without a refund row for too long */
    public function unusedWaits(): array
    {
        $rows = DB::select("SELECT p.id, p.amount_taka FROM payments p WHERE p.unused_entry_id IS NOT NULL AND p.status = 'paid' AND p.paid_at <= ?
            AND NOT EXISTS (SELECT 1 FROM refunds r WHERE r.payment_id = p.id)", [$this->clock->now()->subHours(self::WAITS_TOO_LONG_HOURS)->utc()->format('Y-m-d H:i:s.uP')]);

        return array_map(intval(...), array_column($rows, 'amount_taka', 'id'));
    }

    /**
     * Papers of the last days, and those that stand on the list already, whose lines do not add up to their sum.
     *
     * @return array<string, array{total: int, lines: int}> by the id of the paper
     */
    public function papers(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT x.id, x.total_taka, x.lines_taka FROM (
                SELECT i.id, i.total_taka, (SELECT coalesce(sum(l.amount_taka), 0) FROM invoice_lines l WHERE l.invoice_id = i.id) AS lines_taka
                FROM invoices i
                WHERE i.id IN (SELECT n.id FROM invoices n WHERE n.id >= ? UNION SELECT d.invoice_id FROM money_differences d WHERE d.status = 'open' AND d.kind = 'paper')
            ) x WHERE x.total_taka <> x.lines_taka
            SQL, [IdTime::first($this->clock->now()->subDays(self::PAPER_DAYS))]);
        $papers = [];
        foreach ($rows as $row) {
            $papers[(string) $row->id] = ['total' => (int) $row->total_taka, 'lines' => (int) $row->lines_taka];
        }

        return $papers;
    }

    /**
     * An account of its own for each owner. An owner who is on the list and has no account comes back too.
     *
     * @return list<Wrong>
     */
    private function byOwner(string $code, string $list): array
    {
        return self::wrong(DB::select(<<<SQL
            SELECT a.id AS account_id, coalesce(a.owner_id, l.owner_id) AS owner_id, coalesce(a.balance, 0) AS books, coalesce(l.taka, 0) AS listed
            FROM (SELECT a.id, a.owner_id, b.balance FROM ledger_accounts a LEFT JOIN ledger_balances b ON b.account_id = a.id WHERE a.book = ? AND a.code = ? AND a.owner_type = ?) a
            FULL JOIN ({$list}) l ON l.owner_id = a.owner_id
            WHERE coalesce(a.balance, 0) <> coalesce(l.taka, 0)
            SQL, [Book::MoneyBdt->value, $code, ChartOfAccounts::ownerType($code)]));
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
