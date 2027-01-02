<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\PatientRows;
use App\Modules\Prescriptions\Support\RxLocks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * Prescriptions that were signed before the patient's side stood (plan-WP-17 decisions 8 and 30): each gets its record, its place on the time
 * line, its reminders and its next visit, as a new one gets them with the signature. Found by the record that is missing; nobody is told
 * anew, and what is there already is left alone.
 */
final class FillPatientRowsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(PatientRows $patient, RxLocks $locks): void
    {
        foreach (self::waiting() as $row) {
            try {
                DB::transaction(function () use ($row, $patient, $locks): void {
                    $locks->person($row->person_id);
                    $prescription = $locks->prescription($row->prescription_id);
                    if (self::hasRecord($row->version_id)) {
                        return;
                    }
                    $patient->fill($prescription, PrescriptionVersion::query()->findOrFail($row->version_id), $row->user_id);
                }, 3);
            } catch (Throwable $fault) {
                // One paper that fails keeps no other person without theirs.
                report($fault);
            }
        }
    }

    /** @return list<object{version_id: string, prescription_id: string, person_id: string, user_id: string}&stdClass> */
    private static function waiting(): array
    {
        /** @var list<object{version_id: string, prescription_id: string, person_id: string, user_id: string}&stdClass> $rows */
        $rows = DB::table('prescription_versions as v')->join('prescriptions as p', 'p.id', '=', 'v.prescription_id')->join('doctors as d', 'd.id', '=', 'v.signed_by_doctor_id')
            // One whose health record ended has no row on purpose.
            ->whereNotNull('v.signed_at')->whereNull('v.emptied_at')->whereNotExists(fn ($record) => $record->selectRaw('1')->from('vault_items')->whereColumn('vault_items.prescription_version_id', 'v.id'))
            ->orderBy('v.signed_at')->limit(self::AT_ONCE)->get(['v.id as version_id', 'v.prescription_id', 'p.person_id', 'd.user_id'])->values()->all();

        return $rows;
    }

    private static function hasRecord(string $versionId): bool
    {
        return DB::table('vault_items')->where('prescription_version_id', $versionId)->exists();
    }
}
