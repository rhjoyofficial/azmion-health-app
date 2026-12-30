<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Withdrawals;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Events\WithdrawalMoved;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\DoctorBalance;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutsUnderWay;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A doctor asks for ready money (FR-PAY-10, plan-WP-13 decision 38). Nothing moves in the books before finance agrees. */
final readonly class AskWithdrawal
{
    public function __construct(
        private DoctorPayees $doctors,
        private DoctorBalance $balance,
        private SettingsService $settings,
        private AuditLogger $audit,
    ) {}

    /**
     * @throws PaymentProblem payout_no_account, withdrawal_open (409); withdrawal_too_early, withdrawal_too_much (422 on `amount_taka`)
     * @throws NotFoundHttpException this login is no doctor
     */
    public function handle(User $by, int $taka): WithdrawalRequest
    {
        $doctorId = $this->doctors->doctorOf($by->id) ?? throw new NotFoundHttpException;

        return DB::transaction(function () use ($doctorId, $taka): WithdrawalRequest {
            $doctor = $this->doctors->lock([$doctorId])[$doctorId];
            if ($doctor->account === null) {
                throw new PaymentProblem('payout_no_account_own');
            }
            if (WithdrawalRequest::query()->where('doctor_id', $doctorId)->whereIn('status', PayoutsUnderWay::OPEN)->exists()) {
                throw new PaymentProblem('withdrawal_open');
            }
            $ready = $this->balance->holdReady($doctorId);
            $minimum = $this->settings->int('payouts.min_withdrawal_taka');
            if ($ready < $minimum) {
                throw new PaymentProblem('withdrawal_too_early', 422, 'amount_taka', ['needed_taka' => $minimum - $ready, 'minimum_taka' => $minimum]);
            }
            if ($taka < 1 || $taka > $ready) {
                throw new PaymentProblem('withdrawal_too_much', 422, 'amount_taka', ['ready_taka' => $ready]);
            }
            $request = WithdrawalRequest::query()->create(['doctor_id' => $doctorId, 'amount_taka' => $taka, 'available_at_request_taka' => $ready,
                'minimum_taka_snapshot' => $minimum, 'status' => 'requested']);
            $this->audit->audit('withdrawal.requested', $request, after: ['status' => 'requested', 'doctor_id' => $doctorId, 'amount_taka' => $taka, 'ready_taka' => $ready]);
            WithdrawalMoved::afterCommit($request->id);

            return $request;
        }, 3);
    }
}
