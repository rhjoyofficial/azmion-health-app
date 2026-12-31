<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Desk\DeskCount;
use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Models\User;
use App\Modules\Payments\Actions\Finance\ListWalletPayouts;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\HeldMoneyWaits;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PayoutPlan;
use App\Modules\Payments\Support\RefundQueue;
use Illuminate\Support\Facades\DB;

/** The money that stands still until somebody of finance does something: the same questions as on the first page of money. */
final readonly class MoneyDesk implements DeskWork
{
    public function __construct(private DeskCount $count, private RefundQueue $refunds, private WaitingRows $waiting, private PayoutPlan $plan) {}

    public function linesFor(User $staff): array
    {
        $refunds = $staff->can(MoneyRights::HAND_REFUND);
        // Who agrees to a batch sees the one that waits for a yes, who pays it the one that waits for its payments.
        $runs = array_keys(array_filter(['draft' => $staff->can('payments.payout_runs.approve'), 'approved' => $staff->can('payments.payout_items.mark_paid')]));

        return [
            ...($refunds ? ['refunds_stuck' => fn (): ?DeskLine => $this->count->since($this->refunds->stuck(), 'created_at', MoneyAddress::REFUNDS)] : []),
            ...($staff->can('payments.ledger.read') && $staff->can(MoneyRights::OF_KIND['held_payment'])
                ? ['held_payments' => fn (): ?DeskLine => $this->count->since(HeldMoneyWaits::query(), 'created_at', MoneyAddress::HELD)] : []),
            ...($refunds && $staff->can('payments.ledger.read') ? ['second_person' => fn (): ?DeskLine => $this->count->since($this->waiting->moments($staff), 'asked_at', MoneyAddress::HOME)] : []),
            ...($staff->can('payments.withdrawals.decide')
                ? ['withdrawals' => fn (): ?DeskLine => $this->count->since(WithdrawalRequest::query()->where('status', 'requested'), 'created_at', MoneyAddress::WITHDRAWALS)] : []),
            ...($staff->can(PayoutPlan::RIGHT) && $staff->can('payments.withdrawals.decide')
                ? ['batch_due' => fn (): ?DeskLine => $this->count->due($this->plan->waiting(), 'due_at', MoneyAddress::WITHDRAWALS)] : []),
            ...($runs === [] ? [] : ['payout_batches' => fn (): ?DeskLine => $this->count->since(PayoutRun::query()->whereIn('status', $runs), 'created_at', MoneyAddress::BATCHES)]),
            // A refund that stands still is counted with the refunds.
            ...($staff->can('payments.reconciliation.run') ? ['differences' => fn (): ?DeskLine => $this->count->since(
                MoneyDifference::query()->where('status', 'open')->where('kind', '<>', DifferenceKind::RefundUnknown->value), 'found_at', MoneyAddress::DIFFERENCES)] : []),
            ...($staff->can('payments.balances.adjust') ? ['wallet_payouts' => function (): ?DeskLine {
                [$toAccounts, $unclear] = ListWalletPayouts::waiting();

                return $this->count->since(DB::query()->fromSub($toAccounts->toBase()->select('created_at')->unionAll($unclear->toBase()->select('created_at')), 'payouts'), 'created_at', MoneyAddress::PAYOUTS);
            }] : []),
        ];
    }
}
