<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Office;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionPrivateWarning;
use App\Modules\Prescriptions\Support\OwnSide;
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxProblem;
use Illuminate\Support\Facades\DB;

/**
 * What a doctor was warned of and answered about a medicine that the patient keeps private and has shown to this doctor alone (plan-WP-17
 * decision 17). The signed record says it without the name; the name is here, for two readers: the doctor who signed, while they may read
 * this patient, and the medical lead with a reason that is written down for this reading alone.
 */
final readonly class ReadPrivateWarnings
{
    public function __construct(private AccessLogger $access, private AuditLogger $audit, private OwnSide $sides, private ConsultStates $consults, private RxAccess $doctors) {}

    /**
     * The caller has made sure that this is a medical lead.
     *
     * @return list<array{version: int, medicine: string, text: string, reason: string|null}>
     *
     * @throws RxProblem office_decides: their own side, another medical lead reads it
     */
    public function forLead(User $by, string $prescriptionId, string $reason): array
    {
        $prescription = Prescription::query()->where('status', '<>', 'draft')->findOrFail($prescriptionId);
        if ($this->sides->isOwn($by, $this->consults->get($prescription->consult_id))) {
            $this->audit->audit('prescription.read_refused', $prescription);

            throw new RxProblem('office_decides');
        }

        return DB::transaction(function () use ($prescription, $reason): array {
            $this->access->log($prescription->person_id, $prescription, AccessBasis::StaffPermission);
            $this->audit->audit('prescription.private_warnings_read', $prescription, after: ['number' => $prescription->number], reason: $reason);

            return $this->of($prescription->id);
        });
    }

    /** @return list<array{version: int, medicine: string, text: string, reason: string|null}> */
    public function forSigner(User $doctor, string $prescriptionId): array
    {
        $prescription = $this->doctors->ownPrescription($doctor, $prescriptionId);
        $this->doctors->ownConsult($doctor, $prescription->consult_id);
        $this->access->log($prescription->person_id, $prescription, AccessBasis::Consult);

        return $this->of($prescription->id);
    }

    public static function exist(string $prescriptionId): bool
    {
        return DB::table('prescription_private_warnings as w')->join('prescription_versions as v', 'v.id', '=', 'w.version_id')
            ->where('v.prescription_id', $prescriptionId)->whereNotNull('v.signed_at')->exists();
    }

    /** @return list<array{version: int, medicine: string, text: string, reason: string|null}> only of signed versions, the newest first */
    private function of(string $prescriptionId): array
    {
        return array_values(PrescriptionPrivateWarning::query()->select('prescription_private_warnings.*')
            ->join('prescription_versions as v', 'v.id', '=', 'prescription_private_warnings.version_id')
            ->join('prescription_private_conflicts as n', 'n.id', '=', 'prescription_private_warnings.conflict_id')
            ->join('prescription_items as other', 'other.id', '=', 'n.hidden_item_id')
            ->addSelect(['v.version_no', 'other.name_snapshot'])->where('v.prescription_id', $prescriptionId)->whereNotNull('v.signed_at')
            ->orderByDesc('v.version_no')->orderBy('prescription_private_warnings.warning_id')->get()
            ->map(static fn (PrescriptionPrivateWarning $row): array => ['version' => (int) $row->getAttribute('version_no'), 'medicine' => (string) $row->getAttribute('name_snapshot'),
                'text' => $row->detail_enc, 'reason' => $row->reason_enc])->all());
    }
}
