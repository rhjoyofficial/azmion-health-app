<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Profile;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Support\AccountsProblem;
use Illuminate\Support\Facades\DB;

/**
 * What a patient told the doctor about an allergy, stored in the profile with the doctor as its source (plan-WP-17 decision 7). The caller
 * has asked whether this is the doctor of a consult with this person. Words that stand there already are not written twice.
 */
final readonly class AddAllergyFromDoctor
{
    public function __construct(private AuditLogger $audit, private Clock $clock) {}

    /**
     * @return array{words: string, saidBy: string} the row as it stands in the profile now
     *
     * @throws AccountsProblem health_list_full
     */
    public function handle(User $doctor, string $personId, string $words): array
    {
        return DB::transaction(function () use ($doctor, $personId, $words): array {
            // As in AddAllergy: two at the limit cannot both pass.
            DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]);
            $rows = PersonAllergy::query()->where('person_id', $personId)->get();
            $row = $rows->first(static fn (PersonAllergy $one): bool => mb_strtolower(trim($one->substance)) === mb_strtolower(trim($words)));
            if ($row === null) {
                if ($rows->count() >= AddAllergy::MAX_ROWS) {
                    throw new AccountsProblem('health_list_full', 409);
                }
                $now = $this->clock->now();
                $row = PersonAllergy::query()->create([
                    'person_id' => $personId, 'substance' => trim($words), 'substance_generic' => null, 'reaction_enc' => null, 'severity' => 'unknown',
                    'recorded_by' => $doctor->id, 'source' => 'doctor', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->audit->audit('allergy.added', $row, after: ['substance' => $row->substance, 'source' => 'doctor']);
            }

            return ['words' => $row->substance, 'saidBy' => $row->source];
        }, 2);
    }
}
