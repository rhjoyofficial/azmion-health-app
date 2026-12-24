<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\RequiredDocuments;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Support\PermissionKeys;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * After the approval only a reviewer changes who a doctor is (plan-WP-11 decision 47): the name, the title, the sex, the
 * degrees and the specialities, with a reason and an audit line that has both sides.
 *
 * A speciality that a block of the weekly plan or a coming extra time still uses cannot be taken away: the slot rule goes by
 * the block, so the doctor would stay on sale in a speciality that is no longer theirs. The plan is changed first.
 *
 * A new speciality other than general practice needs the documents the list asks for it, accepted and not over (review of
 * W11-B, M5): a patient chooses a specialist by it. What the doctor has already is not asked again here; the list "documents
 * missing" follows that.
 *
 * @phpstan-type Degree array{degree: string, institute: string|null, year: int|null}
 */
final class UpdateDoctorIdentity
{
    /** An input guard, not a business value (decision 53). */
    public const int MAX_DEGREES = 12;

    /** @var list<string> what the table takes (doctors_sex_check) */
    public const array SEXES = ['female', 'male', 'other'];

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly ReviewGuard $guard,
        private readonly NotSelfRule $notSelf,
        private readonly RequiredDocuments $documents,
        private readonly RecomputeBookability $recompute,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, title: string|null, sex: string, qualifications: list<Degree>}  $typed
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function identity(User $actor, string $doctorId, array $typed, string $reason, ?string $version): void
    {
        $this->change($actor, $doctorId, $reason, $version, function (Doctor $doctor, string $reason) use ($typed): void {
            $degrees = array_slice($typed['qualifications'], 0, self::MAX_DEGREES);
            $before = ['full_name' => $doctor->full_name, 'title' => $doctor->title, 'sex' => $doctor->sex, 'degrees' => $this->degreesOf($doctor->id)];
            $doctor->update(['full_name' => $typed['name'], 'title' => $typed['title'], 'sex' => $typed['sex']]);
            DoctorQualification::query()->where('doctor_id', $doctor->id)->delete();
            foreach ($degrees as $sort => $degree) {
                DoctorQualification::query()->create(['doctor_id' => $doctor->id, ...$degree, 'sort' => $sort + 1]);
            }
            $this->audit->audit('doctor.profile_updated', $doctor, $before,
                ['full_name' => $doctor->full_name, 'title' => $doctor->title, 'sex' => $doctor->sex, 'degrees' => $this->degreesOf($doctor->id)], $reason);
        });
    }

    /**
     * @param  list<string>  $specialityIds
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function specialities(User $actor, string $doctorId, array $specialityIds, string $primaryId, string $reason, ?string $version): void
    {
        $wanted = array_values(array_unique(array_map(strtolower(...), $specialityIds)));
        $primaryId = strtolower($primaryId);

        $this->change($actor, $doctorId, $reason, $version, function (Doctor $doctor, string $reason) use ($wanted, $primaryId): void {
            // Before the plan is read: a plan or extra hours being saved right now are seen, or see what is taken away here.
            CalendarLock::take($doctor->id);
            $held = $this->linksOf($doctor->id);
            $this->assertPossible($doctor->id, $wanted, $primaryId, array_keys($held));

            // One primary at a time (doctor_specialities_one_primary_unique): the old one steps down first.
            DB::table('doctor_specialities')->where('doctor_id', $doctor->id)->update(['is_primary' => false]);
            DB::table('doctor_specialities')->where('doctor_id', $doctor->id)->whereNotIn('speciality_id', $wanted)->delete();
            $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
            foreach ($wanted as $id) {
                DB::table('doctor_specialities')->upsert(
                    [['doctor_id' => $doctor->id, 'speciality_id' => $id, 'is_primary' => $id === $primaryId, 'created_at' => $now, 'updated_at' => $now]],
                    ['doctor_id', 'speciality_id'], ['is_primary', 'updated_at'],
                );
            }
            $this->audit->audit('doctor.profile_updated', $doctor, ['speciality_ids' => array_keys($held), 'primary_speciality_id' => array_search(true, $held, true) ?: null],
                ['speciality_ids' => $wanted, 'primary_speciality_id' => $primaryId], $reason);
            // Blocks without a speciality of their own go by the primary one, so the times follow it.
            ScheduleClash::tell($doctor->id, 'plan_edit', $this->recompute->handle($doctor->id));
        });
    }

    /** @param  Closure(Doctor, string): void  $work */
    private function change(User $actor, string $doctorId, string $reason, ?string $version, Closure $work): void
    {
        $this->guard->check($actor, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, stepUp: false);
        $reason = ReviewGuard::reason($reason);

        DB::transaction(function () use ($actor, $doctorId, $reason, $version, $work): void {
            ETag::check('doctors', $doctorId, $version);
            $doctor = Doctor::query()->whereNull('erased_at')->findOrFail($doctorId);
            $this->guard->stillHolds($actor, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE);
            $this->notSelf->assertNotSelf($actor, $doctorId);
            if (! in_array($doctor->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value], true)) {
                throw new DoctorProblem('doctor_not_approved', 409, namespace: 'doctors_admin');
            }
            $work($doctor, $reason);
            ETag::touch('doctors', $doctorId);
        }, 3);
    }

    /**
     * @param  list<string>  $wanted
     * @param  list<string>  $held
     */
    private function assertPossible(string $doctorId, array $wanted, string $primaryId, array $held): void
    {
        $refuse = fn (string $code, array $facts = []) => throw new DoctorProblem($code, 422, 'specialities', 'doctors_admin', $facts);

        if ($wanted === [] || ! in_array($primaryId, $wanted, true)) {
            $refuse('primary_speciality_missing');
        }
        if (count($wanted) > $this->settings->int('doctors.max_specialities')) {
            $refuse('too_many_specialities');
        }
        $active = DB::table('specialities')->whereIn('id', $wanted)->where('is_active', true)->pluck('id')->all();
        // One that was switched off later may stay, but it is never new and never the primary one.
        if (array_diff($wanted, $active, $held) !== [] || ! in_array($primaryId, $active, true)) {
            $refuse('speciality_not_offered');
        }
        $gone = array_values(array_diff($held, $wanted));
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $used = DB::table('schedule_templates')->where('doctor_id', $doctorId)->whereIn('speciality_id', $gone)->exists()
            || DB::table('schedule_exceptions')->where('doctor_id', $doctorId)->whereIn('speciality_id', $gone)->where('ends_at', '>', $now)->exists();
        if ($used) {
            throw new DoctorProblem('speciality_in_plan', 409, 'specialities', 'doctors_admin');
        }
        if (DB::table('specialities')->whereIn('id', array_values(array_diff($wanted, $held)))->where('is_gp', false)->exists()) {
            $missing = $this->documents->missingForSpeciality($doctorId)->pluck('code')->all();
            if ($missing !== []) {
                $refuse(in_array(DoctorDocumentType::SPECIALIST_CERTIFICATE, $missing, true) ? 'specialist_certificate_missing' : 'speciality_document_missing', ['missing' => $missing]);
            }
        }
    }

    /** @return array<string, bool> speciality id => is it the primary one */
    private function linksOf(string $doctorId): array
    {
        /** @var array<string, bool> $links */
        $links = DB::table('doctor_specialities')->where('doctor_id', $doctorId)->orderBy('speciality_id')->pluck('is_primary', 'speciality_id')->all();

        return $links;
    }

    /** @return list<string> */
    private function degreesOf(string $doctorId): array
    {
        return array_values(DoctorQualification::query()->where('doctor_id', $doctorId)->orderBy('sort')->get()
            ->map(fn (DoctorQualification $row): string => implode(', ', array_filter([$row->degree, $row->institute, $row->year === null ? null : (string) $row->year])))->all());
    }
}
