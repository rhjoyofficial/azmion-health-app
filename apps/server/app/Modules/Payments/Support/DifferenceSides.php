<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Ledger\LedgerAccounts;
use App\Modules\Payments\Models\MoneyDifference;
use Illuminate\Support\Facades\DB;

/** Whose money a difference is about: nobody answers for the own side (plan-WP-13 decision 44). One question for a whole page of them. */
final readonly class DifferenceSides
{
    public function __construct(private LedgerAccounts $accounts) {}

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
            SELECT d.id, coalesce(c.payer_user_id, w.user_id) AS user_id, c.person_id, d.ledger_account_id
            FROM money_differences d
            LEFT JOIN settlement_rows s ON s.id = d.settlement_row_id
            LEFT JOIN refunds r ON r.id = coalesce(d.refund_id, s.refund_id)
            LEFT JOIN invoices i ON i.id = d.invoice_id
            LEFT JOIN payments p ON p.id = coalesce(d.payment_id, s.payment_id)
            LEFT JOIN checkouts c ON c.id = coalesce(p.checkout_id, r.checkout_id, i.checkout_id)
            LEFT JOIN wallet_payouts w ON w.id = coalesce(d.wallet_payout_id, s.wallet_payout_id)
            WHERE d.id = ANY (?::uuid[])
            SQL, ['{'.implode(',', array_keys($sides)).'}']);
        $owners = $this->owners(array_values(array_filter(array_column($rows, 'ledger_account_id'))));
        foreach ($rows as $row) {
            $userId = $row->user_id ?? $owners[$row->ledger_account_id ?? ''] ?? null;
            $sides[$row->id] = $userId === null ? null : [(string) $userId, $row->person_id === null ? null : (string) $row->person_id];
        }

        return $sides;
    }

    /**
     * The login behind the account of a patient or a doctor.
     *
     * @param  list<string>  $accountIds
     * @return array<string, string> by account; one of the company is missing
     */
    private function owners(array $accountIds): array
    {
        $facts = array_filter($this->accounts->facts($accountIds), static fn (array $one): bool => $one['owner_id'] !== null);
        $doctorIds = array_column(array_filter($facts, static fn (array $one): bool => $one['owner_type'] === 'doctor'), 'owner_id');
        $logins = $doctorIds === [] ? [] : DB::table('doctors')->whereIn('id', $doctorIds)->pluck('user_id', 'id')->all();
        $owners = [];
        foreach ($facts as $accountId => $one) {
            $login = match ($one['owner_type']) {
                'user' => $one['owner_id'],
                'doctor' => $logins[$one['owner_id']] ?? null,
                default => null,
            };
            if ($login !== null) {
                $owners[$accountId] = (string) $login;
            }
        }

        return $owners;
    }
}
