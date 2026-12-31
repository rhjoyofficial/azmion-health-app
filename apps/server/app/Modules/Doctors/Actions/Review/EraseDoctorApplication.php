<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\DataRights\ErasureRun;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Jobs\DeleteApplicationFilesJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\ApplicationFiles;
use App\Modules\Doctors\Support\DoctorErasureLog;
use App\Modules\Doctors\Support\ErasureHold;
use App\Modules\Foundation\Actions\TombstoneLogin;
use App\Modules\Foundation\Support\SecondStepLock;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Erases one application that never became a doctor (plan-WP-11 decision 58): the withdrawal of a draft and the two night
 * jobs, nobody else. The `doctors` row and the login stay as tombstones, because evidence nobody may change points at them;
 * everything that says who the person is goes, in one transaction. The files follow after the commit, in a job that tries again.
 *
 * It asks whether the application is due only when it holds the login and the row: until then somebody can send the
 * application again, save it or move its day. The answer is the run, so the log names the rule that was true at that moment.
 */
final class EraseDoctorApplication
{
    public const string NAME = 'Erased applicant';

    /** Never one that is with the reviewers, and never a doctor who works or worked. */
    private const array ERASABLE = [DoctorStatus::Draft, DoctorStatus::ChangesRequested, DoctorStatus::Rejected];

    public function __construct(
        private readonly SecondStepLock $lock,
        private readonly ErasureHold $hold,
        private readonly TombstoneLogin $login,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  Closure(Doctor): ?ErasureRun  $due  asked under the lock; null: leave it */
    public function handle(string $doctorId, Closure $due): ErasureOutcome
    {
        return $this->run($doctorId, $due, isAgain: false);
    }

    /**
     * The second erasure, after the database came back from a copy (EraseApplicationAgain). In an older copy the application may still have been with the
     * reviewers: it goes back to the applicant first, as a reviewer would send it, because the database erases none that is with them.
     */
    public function again(string $doctorId, ErasureRun $run): ErasureOutcome
    {
        return $this->run($doctorId, static fn (): ErasureRun => $run, isAgain: true);
    }

    /** @param  Closure(Doctor): ?ErasureRun  $due */
    private function run(string $doctorId, Closure $due, bool $isAgain): ErasureOutcome
    {
        $userId = (string) Doctor::query()->whereKey($doctorId)->valueOrFail('user_id');

        return DB::transaction(function () use ($doctorId, $userId, $due, $isAgain): ErasureOutcome {
            $this->lock->lockUser($userId);
            // A real write that changes nothing: whoever changes this application now has finished, or waits for us.
            DB::update('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid', [$doctorId]);
            $doctor = Doctor::query()->findOrFail($doctorId);
            $run = $doctor->erased_at === null ? $due($doctor) : null;
            if ($run === null) {
                return ErasureOutcome::NotDue;
            }
            $isWithReviewers = $isAgain && in_array(DoctorStatus::from($doctor->status), [DoctorStatus::Applied, DoctorStatus::UnderReview], true);
            $this->assertNeverADoctor($doctor, $isWithReviewers);
            if ($this->hold->blocks($userId)) {
                return ErasureOutcome::Kept;
            }
            if ($isWithReviewers) {
                $doctor->transitionTo(DoctorStatus::ChangesRequested, 'erased before the restore');
            }
            $this->erase($doctor, $run);

            return ErasureOutcome::Erased;
        }, 3);
    }

    private function erase(Doctor $doctor, ErasureRun $run): void
    {
        $files = ApplicationFiles::of($doctor->id);
        $before = ['erase_after' => $doctor->erase_after, 'retention_override_by' => $doctor->retention_override_by];
        $now = $this->clock->now();

        $this->tombstone($doctor, $now->format('Y-m-d H:i:s.uP'));
        $log = new DoctorErasureLog($run, $now);
        $log->write('doctors', [$doctor->id], 'tombstoned');
        $this->deleteOffers($doctor->id, $log);
        $log->run('doctor_credential_files', 'DELETE FROM doctor_credential_files p USING doctor_credentials c WHERE c.id = p.credential_id AND c.doctor_id = ? RETURNING p.id', [$doctor->id]);
        $log->run('doctor_credentials', 'DELETE FROM doctor_credentials WHERE doctor_id = ? RETURNING id', [$doctor->id]);
        $log->run('doctor_qualifications', 'DELETE FROM doctor_qualifications WHERE doctor_id = ? RETURNING id', [$doctor->id]);
        // These two have no id of their own: the log names the speciality, and the doctor.
        $log->run('doctor_specialities', 'DELETE FROM doctor_specialities WHERE doctor_id = ? RETURNING speciality_id AS id', [$doctor->id]);
        $log->run('doctor_calendars', 'DELETE FROM doctor_calendars WHERE doctor_id = ? RETURNING doctor_id AS id', [$doctor->id]);
        // What TombstoneLogin leaves of a login: the notices, the reminders still planned, and the answers kept for a repeated request.
        $log->run('notifications', 'DELETE FROM notifications WHERE user_id = ? RETURNING id', [$doctor->user_id]);
        $log->run('scheduled_notifications', 'DELETE FROM scheduled_notifications WHERE user_id = ? RETURNING id', [$doctor->user_id]);
        $log->run('idempotency_keys', 'DELETE FROM idempotency_keys WHERE user_id = ? RETURNING id', [$doctor->user_id]);
        $this->audit->audit('doctor.application_erased', $doctor, $before, ['erased_at' => $now], "{$run->ruleKey}: {$run->ruleValue}");
        $this->login->handle(User::query()->findOrFail($doctor->user_id), $run);

        DeleteApplicationFilesJob::queueFor($doctor->id, $files);
    }

    /** One UPDATE: the row is frozen as soon as erased_at stands (doctors_erased_guard). */
    private function tombstone(Doctor $doctor, string $now): void
    {
        DB::table('doctors')->where('id', $doctor->id)->update([
            'full_name' => self::NAME,
            // The number of a sample doctor always starts with SAMPLE- (doctors_sample_bmdc_check).
            'bmdc_number' => ($doctor->is_sample ? 'SAMPLE-' : '')."ERASED-{$doctor->id}",
            'title' => null, 'bio_en' => null, 'bio_bn' => null, 'contact_phone' => null, 'photo_file_id' => null,
            'pending_bio_en' => null, 'pending_bio_bn' => null, 'pending_photo_file_id' => null, 'pending_submitted_at' => null,
            'payout_account_enc' => null,
            'reapply_allowed_from' => null, 'erase_after' => null, 'retention_override_by' => null, 'retention_override_reason' => null,
            'erased_at' => $now,
        ]);
    }

    /** An offer can be deleted only while this door is open for this doctor, and only of an erased one (decision 49). */
    private function deleteOffers(string $doctorId, DoctorErasureLog $log): void
    {
        DB::select("SELECT set_config('dorodi.doctor_erase', ?, true)", [$doctorId]);
        $log->run('doctor_fee_offers', 'DELETE FROM doctor_fee_offers WHERE doctor_id = ? RETURNING id', [$doctorId]);
        DB::select("SELECT set_config('dorodi.doctor_erase', '', true)");
    }

    private function assertNeverADoctor(Doctor $doctor, bool $isWithReviewers): void
    {
        $was = $doctor->approved_at !== null
            || DB::table('doctor_status_history')->where('doctor_id', $doctor->id)->where('to_status', DoctorStatus::Approved->value)->exists();
        if ($was || (! $isWithReviewers && ! in_array(DoctorStatus::from($doctor->status), self::ERASABLE, true))) {
            throw new LogicException("doctor {$doctor->id} is no application that may be erased");
        }
    }
}
