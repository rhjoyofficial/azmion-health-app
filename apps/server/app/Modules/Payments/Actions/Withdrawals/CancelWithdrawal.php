<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Withdrawals;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutRows;
use App\Modules\Payments\Support\Postings;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The doctor takes the own request back, as long as it is in no batch (plan-WP-13 decision 38). Was it approved, the money is ready again (P15). */
final readonly class CancelWithdrawal
{
    public function __construct(private DoctorPayees $doctors, private PayoutRows $rows, private Postings $postings, private AuditLogger $audit) {}

    /**
     * @throws PaymentProblem withdrawal_moved (409)
     * @throws NotFoundHttpException not a request of this doctor
     */
    public function handle(User $by, string $requestId): void
    {
        $doctorId = $this->doctors->doctorOf($by->id) ?? throw new NotFoundHttpException;

        DB::transaction(function () use ($by, $doctorId, $requestId): void {
            $request = $this->rows->lockRequest($requestId);
            if ($request->doctor_id !== $doctorId) {
                throw new NotFoundHttpException;
            }
            $was = $request->status;
            if (! in_array($was, ['requested', 'approved'], true)) {
                throw new PaymentProblem('withdrawal_moved');
            }
            if ($was === 'approved') {
                $this->postings->payoutRefused('withdrawal_request', $request->id, $doctorId, $request->amount_taka, $by->id);
            }
            $request->forceFill(['status' => 'cancelled'])->save();
            $this->audit->audit('withdrawal.cancelled', $request, ['status' => $was], ['status' => 'cancelled', 'doctor_id' => $doctorId, 'amount_taka' => $request->amount_taka]);
        }, 3);
    }
}
