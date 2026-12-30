<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Models\MoneyDifference;
use Illuminate\Support\Facades\DB;

/** Whose money a difference is about: nobody answers for the own side (plan-WP-13 decision 44). One question for a whole page of them. */
final class DifferenceSides
{
    /**
     * @param  iterable<MoneyDifference>  $differences
     * @return array<string, array{0: string, 1: string|null}|null> by difference: the login it belongs to and the patient it was for; null: ours alone
     */
    public function of(iterable $differences): array
    {
        $sides = [];
        foreach ($differences as $one) {
            $sides[$one->id] = null;
        }
        if ($sides === []) {
            return [];
        }
        // A line of the bank's file names a payment, or money that went back to its payer.
        $rows = DB::select(<<<'SQL'
            SELECT d.id, coalesce(c.payer_user_id, w.user_id, o.user_id, CASE WHEN a.owner_type = 'user' THEN a.owner_id END) AS user_id, c.person_id
            FROM money_differences d
            LEFT JOIN settlement_rows s ON s.id = d.settlement_row_id
            LEFT JOIN refunds r ON r.id = coalesce(d.refund_id, s.refund_id)
            LEFT JOIN invoices i ON i.id = d.invoice_id
            LEFT JOIN payments p ON p.id = coalesce(d.payment_id, s.payment_id)
            LEFT JOIN checkouts c ON c.id = coalesce(p.checkout_id, r.checkout_id, i.checkout_id)
            LEFT JOIN wallet_payouts w ON w.id = coalesce(d.wallet_payout_id, s.wallet_payout_id)
            LEFT JOIN ledger_accounts a ON a.id = d.ledger_account_id
            LEFT JOIN doctors o ON a.owner_type = 'doctor' AND o.id = a.owner_id
            WHERE d.id = ANY (?::uuid[])
            SQL, ['{'.implode(',', array_keys($sides)).'}']);
        foreach ($rows as $row) {
            $sides[$row->id] = $row->user_id === null ? null : [(string) $row->user_id, $row->person_id === null ? null : (string) $row->person_id];
        }

        return $sides;
    }
}
