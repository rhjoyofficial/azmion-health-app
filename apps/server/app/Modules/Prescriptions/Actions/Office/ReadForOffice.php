<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Office;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\PrescriptionWords;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Modules\Prescriptions\Support\Words\PatientWords;
use App\Modules\Prescriptions\Support\Words\RecordWords;
use Illuminate\Support\Facades\DB;

/**
 * A supervisor or the medical lead reads what a doctor signed, both parts, with a written reason (plan-WP-17 decision 20 and "Routes").
 * The reason and the reading are written down before a word is given out. A draft is the doctor's work and nobody reads it here.
 */
final readonly class ReadForOffice
{
    public function __construct(private AccessLogger $access, private AuditLogger $audit, private PrescriptionWords $words) {}

    /**
     * @return list<array{version: PrescriptionVersion, patient: PatientWords, record: RecordWords}> the newest first
     *
     * @throws RxProblem
     */
    public function handle(string $prescriptionId, string $reason): array
    {
        $prescription = Prescription::query()->findOrFail($prescriptionId);

        return DB::transaction(function () use ($prescription, $reason): array {
            $signed = $prescription->versions()->whereNotNull('signed_at')->orderByDesc('version_no')->get();
            if ($signed->isEmpty()) {
                throw new RxProblem('not_signed');
            }
            $this->access->log($prescription->person_id, $prescription, AccessBasis::StaffPermission);
            $this->audit->audit('prescription.read_by_office', $prescription, after: ['number' => $prescription->number], reason: $reason);

            return array_values($signed->map(fn (PrescriptionVersion $version): array => [
                'version' => $version,
                'patient' => $this->words->readPatient((string) $version->patient_words_enc),
                'record' => $this->words->readRecord((string) $version->record_words_enc),
            ])->all());
        });
    }
}
