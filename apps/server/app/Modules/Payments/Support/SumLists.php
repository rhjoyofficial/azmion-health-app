<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Ledger\BooksAgainstList;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\DB;

/**
 * The lists that explain nine accounts (plan-WP-13 decision 42; the three of the discounts: plan-WP-14; the partners: plan-WP-22), each held against its account in one statement: so both sides are read
 * at one moment, and a payment that comes meanwhile is on both or on none. What comes back is only what does not agree.
 *
 * @phpstan-import-type Wrong from BooksAgainstList
 */
final class SumLists
{
    public const string DUES = '1200-patient-dues-receivable';

    public const string WALLET_HELD = '2220-patient-wallet-held';

    public const string SHARES = '2100-doctor-payable-pending';

    public const string IN_PAYOUT = '2120-doctor-payable-in-payout';

    public const string OWED_BACK = '2210-refunds-owed';

    public const string PARTNERS = '2300-partner-payable';

    public const string STEPS = '5100-perk-discount-expense';

    public const string COUPONS = '5105-coupon-promo-expense';

    public const string TOKENS = '5130-token-reward-expense';

    private const int WAITS_TOO_LONG_HOURS = 1;

    private const int PAPER_DAYS = 8;

    public function __construct(private readonly Clock $clock, private readonly BooksAgainstList $books) {}

    /** @return list<Wrong> what the patients owe, by the login that owes it */
    public function dues(): array
    {
        return $this->books->byOwner(self::DUES, "SELECT payer_user_id AS owner_id, sum(owed_taka) AS taka FROM patient_dues WHERE status = 'open' GROUP BY 1");
    }

    /** @return list<Wrong> wallet money of the baskets that are at the bank */
    public function walletHeld(): array
    {
        return $this->books->byOwner(self::WALLET_HELD, "SELECT payer_user_id AS owner_id, sum(wallet_used_taka) AS taka FROM checkouts WHERE status = 'awaiting_payment' GROUP BY 1");
    }

    /** @return list<Wrong> the shares of the doctors that are not released */
    public function shares(): array
    {
        return $this->books->byOwner(self::SHARES, 'SELECT doctor_id AS owner_id, sum(share_taka - clawed_back_taka) AS taka FROM doctor_earnings WHERE released_at IS NULL GROUP BY 1');
    }

    /** @return list<Wrong> the withdrawals that were agreed and are not at the bank yet */
    public function inPayout(): array
    {
        return $this->books->byOwner(self::IN_PAYOUT, "SELECT doctor_id AS owner_id, sum(amount_taka) AS taka FROM withdrawal_requests WHERE status IN ('approved', 'in_payout') GROUP BY 1");
    }

    /** @return list<Wrong> the partners' part of paid orders, without what went back (plan-WP-22 decision 19) */
    public function partners(): array
    {
        return $this->books->byOwner(self::PARTNERS, 'SELECT partner_id AS owner_id, sum(partner_share_taka - partner_back_taka) AS taka FROM service_orders WHERE partner_share_taka > 0 GROUP BY 1');
    }

    /**
     * What we owe back: refunds that were not sent whole, payments held for their risk, unused money that has no refund row yet, and wallet
     * money that is agreed and has not arrived.
     *
     * @return list<Wrong>
     */
    public function owedBack(): array
    {
        return $this->books->shared(self::OWED_BACK, <<<'SQL'
            (SELECT coalesce(sum(r.to_send_taka), 0) FROM refunds r WHERE r.status IN ('requested','approved','initiated'))
            + (SELECT coalesce(sum(p.amount_taka), 0) FROM payments p WHERE p.status = 'on_hold' AND p.hold_reason = 'risk')
            + (SELECT coalesce(sum(p.amount_taka), 0) FROM payments p WHERE p.unused_entry_id IS NOT NULL AND p.status = 'paid'
                AND NOT EXISTS (SELECT 1 FROM refunds r WHERE r.payment_id = p.id))
            + (SELECT coalesce(sum(w.amount_taka), 0) FROM wallet_payouts w WHERE w.status IN ('approved','initiated'))
            SQL);
    }

    /** @return list<Wrong> what steps and shop tiers gave, without what came back */
    public function steps(): array
    {
        return $this->given(self::STEPS, 'perk_discount_taka + loyalty_discount_taka', 'tier_taka');
    }

    /** @return list<Wrong> */
    public function coupons(): array
    {
        return $this->given(self::COUPONS, 'coupon_discount_taka', 'coupon_taka');
    }

    /** @return list<Wrong> the taka that tokens have paid */
    public function tokens(): array
    {
        return $this->given(self::TOKENS, 'token_discount_taka', 'token_taka');
    }

    /**
     * @param  literal-string  $given  of `checkouts`
     * @param  literal-string  $back  of `perk_returns`, which the module of the perks writes
     * @return list<Wrong>
     */
    private function given(string $code, string $given, string $back): array
    {
        return $this->books->shared($code, "(SELECT coalesce(sum({$given}), 0) FROM checkouts WHERE status IN ('paid','free','partially_refunded','refunded'))
            - (SELECT coalesce(sum({$back}), 0) FROM perk_returns)");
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
}
