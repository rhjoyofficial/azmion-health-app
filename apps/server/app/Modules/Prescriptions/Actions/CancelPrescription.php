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
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a signed prescription; it counts at once (plan-WP-17 decision 26). By the doctor who signed it, at any time and also when the
 * papers of the doctor have run out; or by the medical lead for a doctor who is gone, and never for their own side (decision 20). An open change goes in the same transaction: what is
 * cancelled cannot come back to life by a signature.
 */
final class CancelPrescription
{
    public function __construct(
        private readonly RxAccess $access,
        private readonly RxLocks $locks,
        private readonly OwnSide $sides,
        private readonly StillSignedIn $signedIn,
        private readonly DropDraft $drafts,
        private readonly PatientRows $patient,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function byDoctor(User $doctor, string $prescriptionId, string $reason): Prescription
    {
        return $this->cancel($doctor, $this->access->ownPrescription($doctor, $prescriptionId), $reason);
    }

    /**
     * The route asks the right and the fresh second step, the controller that this is the medical lead.
     *
     * @throws RxProblem office_decides: their own side, another medical lead does it
     */
    public function byOffice(User $lead, string $prescriptionId, string $reason): Prescription
    {
        $row = Prescription::query()->findOrFail($prescriptionId);
        try {
            return $this->cancel($lead, $row, $reason, forOffice: true);
        } catch (RxProblem $no) {
            if ($no->problem === 'office_decides') {
                // Outside of the transaction, so the refusal does not take its own line away. Without the typed reason: it may name an illness.
                $this->audit->audit('prescription.cancel_refused', $row);
            }
            throw $no;
        }
    }

    private function cancel(User $by, Prescription $row, string $reason, bool $forOffice = false): Prescription
    {
        return DB::transaction(function () use ($by, $row, $reason, $forOffice): Prescription {
            $this->locks->person($row->person_id);
            $this->signedIn->assert($by->id);
            $consult = $this->locks->consult($row->consult_id);
            // Behind the lock of the person: somebody may have come to care for them while this waited.
            if ($forOffice && $this->sides->isOwn($by, $consult)) {
                throw new RxProblem('office_decides');
            }
            $prescription = $this->locks->prescription($row->id);
            if ($prescription->status === 'cancelled') {
                return $prescription;
            }
            if ($prescription->status === 'draft') {
                throw new RxProblem('not_signed');
            }
            $this->drafts->handle($prescription);
            $version = PrescriptionVersion::query()->findOrFail((string) $prescription->current_version_id);
            $version->update(['status' => 'cancelled', 'cancel_reason' => trim($reason), 'cancelled_at' => $this->clock->now(), 'cancelled_by' => $by->id]);
            $prescription->update(['status' => 'cancelled']);
            // That a reason was given, not which: it may name an illness, and it stands in the version for whoever may read that.
            $this->audit->audit('prescription.cancelled', $version, ['status' => 'signed'], ['status' => 'cancelled', 'number' => $prescription->number, 'reason_given' => true]);
            $this->patient->cancelled($prescription, $version);
            $versionId = $version->id;
            DB::afterCommit(static fn () => PrescriptionCancelled::dispatch($prescription->id, $versionId));

            return $prescription;
        }, 3);
    }
}
