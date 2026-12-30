<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Prescriptions\Actions\Drafts\DropDraft;
use App\Modules\Prescriptions\Events\PrescriptionCancelled;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\OwnSide;
use App\Modules\Prescriptions\Support\PatientRows;
use App\Modules\Prescriptions\Support\PrescriptionNotices;
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a signed prescription; it counts at once (plan-WP-17 decision 26). By the doctor who signed it, at any time and also when the
 * papers of the doctor have run out; or by the medical lead for a doctor who is gone, also on their own side, because a dangerous paper
 * cannot wait for a second person. That is marked in the audit log and told to the others. An open change goes in the same transaction: what
 * is cancelled cannot come back to life by a signature.
 */
final class CancelPrescription
{
    public function __construct(
        private readonly RxAccess $access,
        private readonly RxLocks $locks,
        private readonly StillSignedIn $signedIn,
        private readonly DropDraft $drafts,
        private readonly PatientRows $patient,
        private readonly OwnSide $sides,
        private readonly PrescriptionNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function byDoctor(User $doctor, string $prescriptionId, string $reason): Prescription
    {
        return $this->cancel($doctor, $this->access->ownPrescription($doctor, $prescriptionId), $reason);
    }

    /** The route asks the right and the fresh second step, the controller that this is the medical lead. */
    public function byOffice(User $lead, string $prescriptionId, string $reason): Prescription
    {
        return $this->cancel($lead, Prescription::query()->findOrFail($prescriptionId), $reason, byOffice: true);
    }

    private function cancel(User $by, Prescription $row, string $reason, bool $byOffice = false): Prescription
    {
        return DB::transaction(function () use ($by, $row, $reason, $byOffice): Prescription {
            $this->locks->person($row->person_id);
            $this->signedIn->assert($by->id);
            $consult = $this->locks->consult($row->consult_id);
            $prescription = $this->locks->prescription($row->id);
            if ($prescription->status === 'cancelled') {
                return $prescription;
            }
            if ($prescription->status === 'draft') {
                throw new RxProblem('not_signed');
            }
            // Behind the lock of the person: somebody may have come to care for them while this waited.
            $isOwnSide = $byOffice && $this->sides->isOwn($by, $consult);
            $this->drafts->handle($prescription);
            $version = PrescriptionVersion::query()->findOrFail((string) $prescription->current_version_id);
            $version->update(['status' => 'cancelled', 'cancel_reason' => trim($reason), 'cancelled_at' => $this->clock->now(), 'cancelled_by' => $by->id]);
            $prescription->update(['status' => 'cancelled']);
            // That a reason was given, not which: it may name an illness, and it stands in the version for whoever may read that.
            $this->audit->audit('prescription.cancelled', $version, ['status' => 'signed'], ['status' => 'cancelled', 'number' => $prescription->number, 'reason_given' => true,
                ...($byOffice ? ['own_side' => $isOwnSide] : [])]);
            if ($isOwnSide) {
                $this->notices->cancelledOnOwnSide($prescription, $by);
            }
            $this->patient->cancelled($prescription, $version);
            $versionId = $version->id;
            DB::afterCommit(static fn () => PrescriptionCancelled::dispatch($prescription->id, $versionId));

            return $prescription;
        }, 3);
    }
}
