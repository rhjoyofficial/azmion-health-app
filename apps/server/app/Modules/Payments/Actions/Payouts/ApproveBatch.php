<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayee;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutChecks;
use App\Modules\Payments\Support\PayoutRows;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * Another person approves a batch (plan-WP-13 decision 40): from now on the bank may be told to pay. Not who made it, not whose money sits in it,
 * nor of their family. Everything that was asked when it was made is asked again, and whether the money still goes to the account the doctor has
 * now. After this it is frozen: each item ends as paid or failed.
 */
final readonly class ApproveBatch
{
    public function __construct(
        private PayoutRows $rows,
        private DoctorPayees $doctors,
        private PayoutChecks $checks,
        private TwoPeople $people,
        private AuditLogger $audit,
    ) {}

    /** @throws PaymentProblem batch_moved, batch_empty, batch_same_person, batch_account_changed, own_money and what PayoutChecks refuses (409) */
    public function handle(User $by, string $runId): void
    {
        DB::transaction(function () use ($by, $runId): void {
            // Items come and go only with a draft, and only with its row held: read before the lock, compared after it.
            $doctorIds = $this->doctorsIn($runId);
            $doctors = $this->doctors->lock($doctorIds);
            $run = $this->rows->lockRun($runId);
            if ($run->status !== 'draft' || $this->doctorsIn($runId) !== $doctorIds) {
                throw new PaymentProblem('batch_moved');
            }
            if ($doctorIds === []) {
                throw new PaymentProblem('batch_empty');
            }
            if ($this->people->isSamePerson($run->created_by, $by->id)) {
                throw new PaymentProblem('batch_same_person');
            }
            // Before the waiting time of a new account is asked about: waiting does not help this batch, it has to be made anew.
            $this->assertSameAccounts($run->id, $doctors);
            foreach ($doctors as $doctor) {
                $this->checks->assertMayPay($by, $doctor);
            }
            $run->forceFill(['status' => 'approved', 'approved_by' => $by->id])->save();
            $this->audit->audit('payout_run.approved', $run, ['status' => 'draft'], ['status' => 'approved', 'total_taka' => $run->total_taka, 'items_count' => count($doctorIds)]);
        }, 3);
    }

    /**
     * The batch has its own copy of each account. A doctor who changed the account since wants the money elsewhere, maybe away from the old one.
     *
     * @param  array<string, DoctorPayee>  $doctors
     *
     * @throws PaymentProblem batch_account_changed (409)
     */
    private function assertSameAccounts(string $runId, array $doctors): void
    {
        foreach (PayoutItem::query()->where('payout_run_id', $runId)->orderBy('doctor_id')->get() as $item) {
            $doctor = $doctors[$item->doctor_id];
            if ($doctor->account !== null && ! $doctor->account->isSameAs(PayoutAccount::read($item->account_enc))) {
                throw new PaymentProblem('batch_account_changed', facts: ['doctor' => $doctor->name]);
            }
        }
    }

    /** @return list<string> */
    private function doctorsIn(string $runId): array
    {
        return array_values(PayoutItem::query()->where('payout_run_id', $runId)->orderBy('doctor_id')->pluck('doctor_id')->map(strval(...))->all());
    }
}
