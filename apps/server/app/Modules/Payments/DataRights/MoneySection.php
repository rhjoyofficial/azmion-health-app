<?php

declare(strict_types=1);

namespace App\Modules\Payments\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Ledger\OwnerBalances;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * `payments.money` (plan-WP-13 decision 48): the money of a person in the copy of their data (MoneyCopy) and at a deletion.
 *
 * A deletion keeps every row for the years of the money and takes the free words out of them: what the payer wrote, and what the office
 * wrote about the payer. They go with the account of the PAYER, never with that of the colleague who wrote them: that is office work and
 * stays with the money. Why a limit of the office was changed names no payer and stays too.
 *
 * An account with money in it does not come here at all: see WalletMoneyBlocker and the two beside it.
 */
final class MoneySection implements PersonDataSection
{
    public const string KEY = 'payments.money';

    /** Stands where words stood and the database wants some. */
    public const string ERASED = '(erased)';

    /** The same where it wants ten letters. The guard of `money_approvals` lets exactly this through (2026_12_24_013016). */
    public const string ERASED_REASON = '(erased text)';

    private const string RECORD = 'part of the money records, retention.finance.years, plan-WP-13 decision 48';

    public function __construct(private readonly MoneyCopy $copy, private readonly OwnerBalances $balances) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['checkouts', 'payments', 'refunds', 'patient_dues', 'invoices', OwnerBalances::TABLE, 'money_approvals', 'money_differences', 'settlement_rows', 'refund_requests',
            'wallet_payouts', 'wallet_adjustments'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $this->copy->write(self::KEY, $personId, $bundle);
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $report = new ErasureReport;
        $login = $ctx->userId;
        if ($login !== null) {
            $this->takeWordsOut($report, $ctx, $login);
        }

        $ofThem = static fn (Builder $query, string $person = 'person_id', string $payer = 'payer_user_id'): Builder => $query
            ->where(static fn (Builder $either) => $either->where($person, $personId)->when($login !== null, static fn (Builder $also) => $also->orWhere($payer, $login)));
        $baskets = static fn (): Builder => $ofThem(DB::table('checkouts'))->select('id');
        $kept = [
            'checkouts' => $baskets(),
            'payments' => DB::table('payments')->whereIn('checkout_id', $baskets()),
            'refunds' => DB::table('refunds')->whereIn('checkout_id', $baskets()),
            'patient_dues' => $ofThem(DB::table('patient_dues')),
            'invoices' => DB::table('invoices')->whereIn('checkout_id', $baskets()),
        ];
        // Several sections speak about files, so this one only does when it keeps some.
        $papers = DB::table('files')->where('owner_person_id', $personId)->whereNull('deleted_at')->whereRaw(InvoicePapers::CONDITION)->count();
        if ($papers > 0) {
            $report->kept('files', $papers, self::RECORD);
        }
        if ($login !== null) {
            $report->kept(OwnerBalances::TABLE, count($this->balances->accounts('user', $login)), self::RECORD);
            $kept['money_approvals'] = DB::table('money_approvals')->where('beneficiary_user_id', $login);
            $kept['refund_requests'] = DB::table('refund_requests')->where(static fn (Builder $query) => $query->where('asked_by', $login)->orWhere('for_user_id', $login));
            $kept['wallet_payouts'] = DB::table('wallet_payouts')->where('user_id', $login);
            $kept['wallet_adjustments'] = DB::table('wallet_adjustments')->where('user_id', $login);
        }
        foreach ($kept as $table => $rows) {
            $report->kept($table, $rows->count(), self::RECORD);
        }

        return $report;
    }

    /** Every place with free words about this payer (person-data-map, `anonymise`). */
    private function takeWordsOut(ErasureReport $report, ErasureContext $ctx, string $payer): void
    {
        self::empty($report, $ctx, 'refund_requests', ['reason', 'answer'], <<<'SQL'
            UPDATE refund_requests SET reason = ?, answer = CASE WHEN answer IS NULL THEN NULL ELSE ? END
            WHERE for_user_id = ? AND (reason <> ? OR answer <> ?) RETURNING id
            SQL, [self::ERASED, self::ERASED, $payer, self::ERASED, self::ERASED]);
        self::empty($report, $ctx, 'payments', ['hold_note'], <<<'SQL'
            UPDATE payments SET hold_note = NULL
            WHERE hold_note IS NOT NULL AND checkout_id IN (SELECT id FROM checkouts WHERE payer_user_id = ?) RETURNING id
            SQL, [$payer]);
        // Only the words: the sums and the rules in it are the proof of the money.
        self::empty($report, $ctx, 'refunds', ['rule_snapshot'], <<<'SQL'
            UPDATE refunds SET rule_snapshot = rule_snapshot - 'note'
            WHERE jsonb_exists(rule_snapshot, 'note') AND checkout_id IN (SELECT id FROM checkouts WHERE payer_user_id = ?) RETURNING id
            SQL, [$payer]);
        // One that waits has no fixed words yet, and it blocks the deletion (MoneyUnderWayBlocker).
        self::empty($report, $ctx, 'money_approvals', ['reason'], <<<'SQL'
            UPDATE money_approvals SET reason = ? WHERE beneficiary_user_id = ? AND status <> 'pending' AND reason <> ? RETURNING id
            SQL, [self::ERASED_REASON, $payer, self::ERASED_REASON]);
        self::empty($report, $ctx, 'patient_dues', ['waive_reason'], <<<'SQL'
            UPDATE patient_dues SET waive_reason = ? WHERE payer_user_id = ? AND waive_reason <> ? RETURNING id
            SQL, [self::ERASED, $payer, self::ERASED]);
        self::empty($report, $ctx, 'wallet_adjustments', ['reason'], <<<'SQL'
            UPDATE wallet_adjustments SET reason = ? WHERE user_id = ? AND reason <> ? RETURNING id
            SQL, [self::ERASED_REASON, $payer, self::ERASED_REASON]);
        // Every one of them has ended: an open one blocks the deletion (MoneyUnderWayBlocker). The last digits stay with the money.
        self::empty($report, $ctx, 'wallet_payouts', ['account_name', 'account_enc'], <<<'SQL'
            UPDATE wallet_payouts SET account_name = NULL, account_enc = NULL WHERE user_id = ? AND ended_at IS NOT NULL AND account_enc IS NOT NULL RETURNING id
            SQL, [$payer]);
        self::empty($report, $ctx, 'settlement_rows', ['resolution_note'], <<<'SQL'
            UPDATE settlement_rows SET resolution_note = ?
            WHERE resolution_note <> ? AND (payment_id IN (SELECT p.id FROM payments p JOIN checkouts c ON c.id = p.checkout_id WHERE c.payer_user_id = ?)
                OR refund_id IN (SELECT r.id FROM refunds r JOIN checkouts c ON c.id = r.checkout_id WHERE c.payer_user_id = ?)
                OR wallet_payout_id IN (SELECT w.id FROM wallet_payouts w WHERE w.user_id = ?)) RETURNING id
            SQL, [self::ERASED_REASON, self::ERASED_REASON, $payer, $payer, $payer]);
        // A difference names a payment, a refund, a paper, a line of the bank or an account, mostly one of them alone (CompareSums).
        self::empty($report, $ctx, 'money_differences', ['note'], <<<'SQL'
            WITH paid AS (SELECT p.id FROM payments p JOIN checkouts c ON c.id = p.checkout_id WHERE c.payer_user_id = ?)
            UPDATE money_differences SET note = ?
            WHERE note <> ? AND (payment_id IN (SELECT id FROM paid)
                OR settlement_row_id IN (SELECT s.id FROM settlement_rows s JOIN paid ON paid.id = s.payment_id)
                OR refund_id IN (SELECT r.id FROM refunds r JOIN checkouts c ON c.id = r.checkout_id WHERE c.payer_user_id = ?)
                OR wallet_payout_id IN (SELECT w.id FROM wallet_payouts w WHERE w.user_id = ?)
                OR invoice_id IN (SELECT i.id FROM invoices i JOIN checkouts c ON c.id = i.checkout_id WHERE c.payer_user_id = ?)
                OR ledger_account_id = ANY (?::uuid[])) RETURNING id
            SQL, [$payer, self::ERASED_REASON, self::ERASED_REASON, $payer, $payer, $payer, '{'.implode(',', $this->balances->accounts('user', $payer)).'}']);
    }

    /**
     * @param  list<string>  $columns
     * @param  literal-string  $sql
     * @param  list<mixed>  $bindings
     */
    private static function empty(ErasureReport $report, ErasureContext $ctx, string $table, array $columns, string $sql, array $bindings): void
    {
        $report->anonymised($table, ErasureLog::anonymise($ctx, $table, $sql, $bindings), $columns);
    }
}
