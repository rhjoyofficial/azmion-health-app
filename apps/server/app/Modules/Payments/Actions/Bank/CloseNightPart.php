<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Bank;

use App\Core\Notify\NotificationLink;
use App\Core\Time\Clock;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\NightPart;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\NightRuns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** The end of one part of a night: what the limit left is counted and said, and finance hears once that something new does not agree. */
final class CloseNightPart
{
    /** So long the bank may say nothing about a paid payment; then a person has to know. */
    private const int NOT_CONFIRMED_DAYS = 7;

    public function __construct(private readonly NightRuns $runs, private readonly MoneyNotices $notices, private readonly Clock $clock) {}

    /** @param int $left rows the limit did not let us ask about. Returns false when another batch has the night now. */
    public function handle(NightRun $run, int $left = 0): bool
    {
        $isClosed = DB::transaction(function () use ($run, $left): bool {
            $isMine = $this->runs->write($run, ['finished_at' => $this->clock->now(), 'busy_until' => null, 'not_asked' => $run->not_asked + $left]);
            if ($isMine && $run->part === NightPart::Paid->value) {
                $this->listNotConfirmed();
            }

            return $isMine;
        });
        if ($isClosed && $left > 0) {
            Log::error('payments.night_limit_reached', ['part' => $run->part, 'not_asked' => $left]);
        }
        if ($isClosed && $run->part === NightPart::Payments->value) {
            $this->tellFinance($run);
        }

        return $isClosed;
    }

    /** A paid payment that is still not compared after a week does not drop out in silence. From now on it is asked by its difference. */
    private function listNotConfirmed(): void
    {
        $now = $this->clock->now()->utc()->format('Y-m-d H:i:s.uP');
        DB::insert(<<<'SQL'
            INSERT INTO money_differences (kind, payment_id, expected_paisa, found_paisa, found_at, last_seen_at, created_at, updated_at)
            SELECT 'ours_only', p.id, coalesce(p.confirmed_paisa, p.amount_taka * 100), 0, x.now, x.now, x.now, x.now
            FROM payments p, (SELECT ?::timestamptz AS now) x
            WHERE p.compared_at IS NULL AND p.session_key IS NOT NULL AND p.status IN ('paid','partially_refunded','refunded')
              AND p.paid_at <= x.now - make_interval(days => ?)
              AND NOT EXISTS (SELECT 1 FROM money_differences d WHERE d.payment_id = p.id AND d.kind = 'ours_only' AND d.status = 'solved')
            ON CONFLICT (kind, payment_id, refund_id, settlement_row_id, ledger_account_id, invoice_id, wallet_payout_id) WHERE status = 'open' DO NOTHING
            SQL, [$now, self::NOT_CONFIRMED_DAYS]);
    }

    private function tellFinance(NightRun $run): void
    {
        $kinds = [DifferenceKind::BankOnly->value, DifferenceKind::OursOnly->value, DifferenceKind::Amount->value, DifferenceKind::Twice->value];
        $new = MoneyDifference::query()->where('status', 'open')->where('found_at', '>=', $run->started_at->utc()->format('Y-m-d H:i:s.uP'))
            ->whereIn('kind', $kinds)->orderBy('found_at')->value('id');
        if (is_string($new)) {
            $this->notices->finance('payments.reconciliation.run', MoneyNotices::FOR_FINANCE_DIFFERENCE, new NotificationLink('money_difference', $new));
        }
    }
}
