<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutChecks;
use App\Modules\Payments\Support\PayoutRows;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Approved requests become a batch for the bank (plan-WP-13 decision 40, RT-10), as a draft that somebody else must approve. One request that may
 * not be paid stops the whole batch, by the name of its doctor. The account is copied into the item: a change of tomorrow does not turn the money
 * of today round (M14). Nothing moves in the books here: the approval of the request has done it.
 */
final readonly class MakeBatch
{
    public function __construct(private PayoutRows $rows, private DoctorPayees $doctors, private PayoutChecks $checks, private AuditLogger $audit) {}

    /**
     * @param  array<array-key, string>  $requestIds
     * @param  string  $scheduledFor  the day of the transfer in Dhaka, `Y-m-d`
     *
     * @throws PaymentProblem batch_empty, withdrawal_moved, own_money and what PayoutChecks refuses (409)
     */
    public function handle(User $by, array $requestIds, string $scheduledFor): PayoutRun
    {
        $requestIds = array_values(array_unique($requestIds));
        if ($requestIds === []) {
            throw new PaymentProblem('batch_empty');
        }

        return DB::transaction(function () use ($by, $requestIds, $scheduledFor): PayoutRun {
            $doctors = $this->doctors->lock(WithdrawalRequest::query()->whereKey($requestIds)->pluck('doctor_id')->all());
            $requests = $this->rows->lockRequests($requestIds);
            // Another batch has one of them already (M13), or the doctor took it back.
            if ($requests->count() !== count($requestIds) || $requests->contains(static fn (WithdrawalRequest $one): bool => $one->status !== 'approved')) {
                throw new PaymentProblem('withdrawal_moved');
            }
            foreach ($doctors as $doctor) {
                $this->checks->assertMayPay($by, $doctor);
            }

            $run = PayoutRun::query()->create(['scheduled_for' => $scheduledFor, 'status' => 'draft', 'created_by' => $by->id, 'total_taka' => (int) $requests->sum('amount_taka')]);
            foreach ($requests as $request) {
                $account = $doctors[$request->doctor_id]->account ?? throw new LogicException("doctor {$request->doctor_id} has no account");
                $item = PayoutItem::query()->create(['payout_run_id' => $run->id, 'withdrawal_request_id' => $request->id, 'doctor_id' => $request->doctor_id,
                    'amount_taka' => $request->amount_taka, 'method' => $account->method, 'status' => 'pending', 'account_enc' => $account->toText(), 'account_last4' => $account->last4()]);
                $request->forceFill(['status' => 'in_payout', 'payout_item_id' => $item->id])->save();
            }
            $this->audit->audit('payout_run.made', $run, after: ['status' => 'draft', 'total_taka' => $run->total_taka, 'items_count' => $requests->count()]);

            return $run;
        }, 3);
    }
}
