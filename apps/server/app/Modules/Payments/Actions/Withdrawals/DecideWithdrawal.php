<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Withdrawals;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Events\WithdrawalMoved;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\DoctorBalance;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutRows;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * Finance answers a request for a withdrawal (plan-WP-13 decision 38, P14). Nobody answers for themselves or their own family.
 *
 * The ready balance is held and read again: a refund at the same moment has taken from it already, or waits and finds the rest (M12). A request
 * that is no longer covered is sent back, with a reason the doctor reads; the approver sees which of the two happened.
 */
final readonly class DecideWithdrawal
{
    /** What stands in `reject_reason` when the money is not there any more. Its words: `earnings.reason.not_covered`. */
    public const string NOT_COVERED = 'not_covered';

    public function __construct(
        private PayoutRows $rows,
        private DoctorPayees $doctors,
        private DoctorBalance $balance,
        private TwoPeople $people,
        private Postings $postings,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /**
     * @return bool false: it is not covered any more, and went back to the doctor
     *
     * @throws PaymentProblem own_money, withdrawal_moved (409)
     */
    public function approve(User $by, string $requestId): bool
    {
        return DB::transaction(function () use ($by, $requestId): bool {
            $request = $this->mine($by, $requestId, ['requested']);
            if ($this->balance->holdReady($request->doctor_id) < $request->amount_taka) {
                $this->sendBack($by, $request, self::NOT_COVERED);

                return false;
            }
            $entryId = $this->postings->withdrawalApproved($request->id, $request->doctor_id, $request->amount_taka, $by->id);
            $request->forceFill(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => $this->clock->now(), 'approval_entry_id' => $entryId])->save();
            $this->audit->audit('withdrawal.approved', $request, ['status' => 'requested'], $this->facts($request));
            WithdrawalMoved::afterCommit($request->id);

            return true;
        }, 3);
    }

    /**
     * No, with a reason the doctor reads. Also for a request that was approved and is in no batch yet: then the money is ready again (P15).
     *
     * @throws PaymentProblem own_money, withdrawal_moved (409)
     */
    public function reject(User $by, string $requestId, string $reason): void
    {
        DB::transaction(function () use ($by, $requestId, $reason): void {
            $request = $this->mine($by, $requestId, ['requested', 'approved']);
            if ($request->status === 'approved') {
                $this->postings->payoutRefused('withdrawal_request', $request->id, $request->doctor_id, $request->amount_taka, $by->id);
            }
            $this->sendBack($by, $request, $reason);
        }, 3);
    }

    /** @param list<string> $from the states it may be in */
    private function mine(User $by, string $requestId, array $from): WithdrawalRequest
    {
        $request = $this->rows->lockRequest($requestId);
        $this->people->assertNotOwn($by, $this->doctors->of([$request->doctor_id])[$request->doctor_id]->userId);
        if (! in_array($request->status, $from, true)) {
            throw new PaymentProblem('withdrawal_moved');
        }

        return $request;
    }

    private function sendBack(User $by, WithdrawalRequest $request, string $reason): void
    {
        $was = $request->status;
        $request->forceFill(['status' => 'rejected', 'decided_by' => $by->id, 'decided_at' => $this->clock->now(), 'reject_reason' => $reason])->save();
        // The words stand in the row, where the doctor reads them, and not a second time in the audit log.
        $this->audit->audit('withdrawal.rejected', $request, ['status' => $was], $this->facts($request));
        WithdrawalMoved::afterCommit($request->id);
    }

    /** @return array<string, mixed> */
    private function facts(WithdrawalRequest $request): array
    {
        return ['status' => $request->status, 'doctor_id' => $request->doctor_id, 'amount_taka' => $request->amount_taka];
    }
}
