<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Drafts;

use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Models\User;
use App\Modules\Accounts\Actions\Profile\AddAllergy;
use App\Modules\Accounts\Models\PersonAllergy;
use Illuminate\Support\Facades\DB;
use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;

/**
 * "Add to the profile": what the patient said about an allergy today is stored there, with the doctor as its source (plan-WP-17 decision
 * 7). The tap is the doctor's. Words that stand there already are not written twice.
 */
final class AddAllergyFromConsult
{
    public function __construct(private readonly RxAccess $access, private readonly RxLocks $locks, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    public function handle(User $doctor, string $consultId, string $words): PersonAllergy
    {
        return DB::transaction(function () use ($doctor, $consultId, $words): PersonAllergy {
            $consult = $this->access->ownConsult($doctor, $consultId);
            $this->locks->person($consult->person_id);
            $rows = PersonAllergy::query()->where('person_id', $consult->person_id)->get();
            $there = $rows->first(static fn (PersonAllergy $one): bool => mb_strtolower(trim($one->substance)) === mb_strtolower(trim($words)));
            if ($there !== null) {
                return $there;
            }
            if ($rows->count() >= AddAllergy::MAX_ROWS) {
                throw new RxProblem('allergies_full', field: 'words');
            }
            $now = $this->clock->now();
            $row = PersonAllergy::query()->create([
                'person_id' => $consult->person_id, 'substance' => trim($words), 'substance_generic' => null, 'reaction_enc' => null, 'severity' => 'unknown',
                'recorded_by' => $doctor->id, 'source' => 'doctor', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->audit('allergy.added', $row, after: ['substance' => $row->substance, 'source' => 'doctor']);

            return $row;
        }, 2);
    }
}
