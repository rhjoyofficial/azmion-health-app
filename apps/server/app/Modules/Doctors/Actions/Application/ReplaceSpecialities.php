<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Doctors\Support\PapersToCheckAgain;
use Illuminate\Support\Facades\DB;

/**
 * The specialities of an application, the whole list at once, exactly one of them the primary one (plan-WP-11 decision 12).
 * They decide which documents are asked for, and a new claim lets the accepted certificate wait for a reviewer again
 * (PapersToCheckAgain). No free times hang on them yet: only an application comes here.
 */
final class ReplaceSpecialities
{
    public function __construct(
        private readonly OwnDoctor $own,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly PapersToCheckAgain $papers,
    ) {}

    /**
     * @param  list<string>  $ids
     *
     * @throws DoctorProblem
     */
    public function handle(User $user, array $ids, string $primaryId): void
    {
        $ids = array_values(array_unique(array_map(strtolower(...), $ids)));
        $primaryId = strtolower($primaryId);
        if ($ids === [] || count($ids) > $this->settings->int('doctors.max_specialities')) {
            throw new DoctorProblem('too_many_specialities', 422, 'specialities', 'doctors');
        }
        if (! in_array($primaryId, $ids, true)) {
            throw new DoctorProblem('primary_not_chosen', 422, 'primary', 'doctors');
        }

        DB::transaction(function () use ($user, $ids, $primaryId): void {
            $doctor = $this->own->lockApplication($user);
            if (Speciality::query()->whereIn('id', $ids)->where('is_active', true)->count() !== count($ids)) {
                throw new DoctorProblem('speciality_not_offered', 422, 'specialities', 'doctors');
            }

            $before = self::facts($doctor);
            $doctor->specialities()->detach();
            foreach ($ids as $id) {
                $doctor->specialities()->attach($id, ['is_primary' => $id === $primaryId]);
            }
            ETag::touch('doctors', $doctor->id);
            $this->audit->audit('doctor.profile_updated', $doctor, $before, self::facts($doctor));
            $this->papers->reset($doctor, PapersToCheckAgain::specialityChanges($before['speciality_ids'], $before['primary_speciality_id'], $ids, $primaryId));
        }, 3);
    }

    /** @return array{speciality_count: int, speciality_ids: list<string>, primary_speciality_id: string|null} */
    private static function facts(Doctor $doctor): array
    {
        $rows = DB::table('doctor_specialities')->where('doctor_id', $doctor->id)->orderBy('speciality_id')->get(['speciality_id', 'is_primary']);

        return [
            'speciality_count' => $rows->count(),
            'speciality_ids' => array_values($rows->map(fn (object $row): string => (string) $row->speciality_id)->all()),
            'primary_speciality_id' => $rows->firstWhere('is_primary', true)?->speciality_id,
        ];
    }
}
