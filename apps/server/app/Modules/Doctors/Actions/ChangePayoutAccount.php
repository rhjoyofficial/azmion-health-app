<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Payments\Contracts\DoctorPayouts;
use App\Modules\Payments\Contracts\PayoutAccount;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The account that the earnings of a doctor go to (plan-WP-13 decision 39), entered by the doctor and by nobody else. Every change is told to the
 * doctor on every way we have, and no batch pays to it for `payouts.bank_change_cooloff_hours`. The first account counts as a change too: a
 * stranger in a login could enter it as well as change it. The same account again is no change.
 */
final readonly class ChangePayoutAccount
{
    public function __construct(private OwnDoctor $own, private DoctorPayouts $payouts, private AuditLogger $audit, private Clock $clock) {}

    /**
     * @return bool false: it was this account already
     *
     * @throws ModelNotFoundException 404: this login is no doctor who works here
     * @throws DoctorProblem account_stopped (409): number and second step were just changed, and finance has not spoken to the doctor
     */
    public function handle(User $by, PayoutAccount $account): bool
    {
        return DB::transaction(function () use ($by, $account): bool {
            // The same row that a batch takes: it is made with the old account before this, or finds the new one (M14).
            $doctor = $this->own->lockPractising($by);
            if ($this->payouts->isStoppedAfterRecovery($doctor->id)) {
                throw new DoctorProblem('account_stopped', 409, namespace: 'earnings');
            }
            if ($doctor->payout_account_enc === $account->toText()) {
                return false;
            }
            $before = ['payout_account_changed_at' => $doctor->payout_account_changed_at];
            $doctor->forceFill(['payout_account_enc' => $account->toText(), 'payout_account_changed_at' => $this->clock->now()])->save();
            $this->audit->audit('doctor.payout_account_changed', $doctor, $before, ['payout_account_changed_at' => $doctor->payout_account_changed_at, 'kind' => $account->method]);
            SecurityNotices::sendAfterCommit($by, 'security.payout_account_changed');

            return true;
        }, 3);
    }
}
