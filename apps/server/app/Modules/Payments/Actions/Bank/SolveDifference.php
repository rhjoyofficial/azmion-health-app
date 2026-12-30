<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Bank;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\SettlementRow;
use App\Modules\Payments\Support\DifferenceSides;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * A person says how a difference came about (plan-WP-13 decision 41). It moves no money: the same numbers are not shown again, other numbers are.
 * A refund that nobody can say anything about is answered on its own page (TellPanel), because there the answer moves money.
 */
final readonly class SolveDifference
{
    public function __construct(private TwoPeople $people, private DifferenceSides $sides, private AuditLogger $audit, private Clock $clock) {}

    /**
     * @param  string  $note  10 letters or more
     *
     * @throws PaymentProblem difference_closed, difference_is_refund, own_money (409)
     */
    public function handle(User $by, string $differenceId, string $note): void
    {
        DB::transaction(function () use ($by, $differenceId, $note): void {
            $difference = MoneyDifference::query()->lockForUpdate()->findOrFail($differenceId);
            if ($difference->status !== 'open') {
                throw new PaymentProblem('difference_closed');
            }
            if ($difference->kind === DifferenceKind::RefundUnknown->value) {
                throw new PaymentProblem('difference_is_refund');
            }
            $side = $this->sides->of([$difference])[$difference->id];
            if ($side !== null) {
                $this->people->assertNotOwn($by, ...$side);
            }
            $difference->forceFill(['status' => 'solved', 'solved_by' => $by->id, 'solved_at' => $this->clock->now(), 'note' => $note])->save();
            if ($difference->settlement_row_id !== null) {
                SettlementRow::query()->findOrFail($difference->settlement_row_id)->update(['resolved_by' => $by->id]);
            }
            // Words about a payer stand in the row and nowhere else: from there they can go with the account (as in TwoPeople).
            $this->audit->audit('money_difference.solved', $difference, after: ['status' => 'solved', 'kind' => $difference->kind], reason: $side === null ? $note : null);
        }, 3);
    }
}
