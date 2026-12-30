<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Audit\AuditLogger;
use App\Core\DataRights\ErasureRun;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Enums\SwapCloseReason;
use App\Modules\Doctors\Jobs\DeleteApplicationFilesJob;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Payments\Contracts\DoctorPayouts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Removes what a doctor needed to work here, once the doctor has left (plan-WP-11 decision 19 class (b), decision 23):
 * documents, photo, bio, contact phone, payout account, weekly plan, fee offers, templates, and what was typed in swap requests. Who
 * signed the prescriptions stays: name, title, number, degrees, specialities, reviews, consent, and the fees.
 *
 * "Mark as left" calls it as its last step, inside its transaction, after the status moved and the free times went. While a
 * patient with the same number is on hold nothing is removed (ErasureHold) and the doctor has left all the same; the night
 * job asks again. The same while we owe the doctor money (WP-13): the account to pay to would be gone.
 */
final class LeftDoctorData
{
    public const string RULE = 'doctors.doctor.left';

    /** Where the database asks for a reason (duty_shift_swap_requests_reason_check). */
    private const string NO_REASON = 'erased';

    public function __construct(
        private readonly SecondStepLock $lock,
        private readonly ErasureHold $hold,
        private readonly DoctorPayouts $payouts,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @return list<string> doctors who left and whose working data is still here */
    public static function waiting(): array
    {
        return array_values(self::kept()->orderBy('d.id')->pluck('d.id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    /** Has this one left, and is the working data still here? Whoever writes something back asks it under the lock of the doctor. */
    public static function isHere(string $doctorId): bool
    {
        return self::kept()->where('d.id', $doctorId)->exists();
    }

    private static function kept(): Builder
    {
        return DB::table('doctors as d')->where('d.status', DoctorStatus::Left->value)
            ->whereNotExists(fn ($log) => $log->selectRaw('1')->from('deletion_logs as g')->where('g.data_type', 'doctors')->whereColumn('g.record_id', 'd.id'));
    }

    /**
     * NotDue: it was done before. Kept: it cannot be done yet, and nothing was.
     *
     * @param  ErasureRun|null  $run  of a sweep; without one the rule is "left", and today
     */
    public function handle(string $doctorId, ?ErasureRun $run = null): ErasureOutcome
    {
        $userId = (string) Doctor::query()->whereKey($doctorId)->valueOrFail('user_id');

        return DB::transaction(function () use ($doctorId, $userId, $run): ErasureOutcome {
            $this->lock->lockUser($userId);
            DB::update('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid', [$doctorId]);
            $doctor = Doctor::query()->findOrFail($doctorId);
            if ($doctor->status !== DoctorStatus::Left->value) {
                throw new LogicException("doctor {$doctorId} has not left");
            }
            if (! in_array($doctorId, self::waiting(), true)) {
                return ErasureOutcome::NotDue;
            }
            if ($this->hold->blocks($userId) || $this->payouts->isOwedMoney($doctorId)) {
                return ErasureOutcome::Kept;
            }
            $now = $this->clock->now();
            $this->remove($doctor, $now, $run ?? new ErasureRun('retention', self::RULE, DhakaTime::date($now), (string) Str::uuid7()));

            return ErasureOutcome::Erased;
        }, 3);
    }

    private function remove(Doctor $doctor, CarbonImmutable $now, ErasureRun $run): void
    {
        $log = new DoctorErasureLog($run, $now);
        $files = ApplicationFiles::of($doctor->id);

        DB::table('doctors')->where('id', $doctor->id)->update([
            'bio_en' => null, 'bio_bn' => null, 'contact_phone' => null, 'photo_file_id' => null,
            'pending_bio_en' => null, 'pending_bio_bn' => null, 'pending_photo_file_id' => null, 'pending_submitted_at' => null,
            'payout_account_enc' => null,
        ]);
        $this->payouts->forgetAskedAccount($doctor->id);
        $log->write('doctors', [$doctor->id], 'anonymised');
        $this->deleteOffers($doctor->id, $log);
        $log->run('doctor_credential_files', 'DELETE FROM doctor_credential_files p USING doctor_credentials c WHERE c.id = p.credential_id AND c.doctor_id = ? RETURNING p.id', [$doctor->id]);
        $log->run('doctor_credentials', 'DELETE FROM doctor_credentials WHERE doctor_id = ? RETURNING id', [$doctor->id]);
        // The plan of the future is gone already, with its free times. What is left are days off of the past, with their notes.
        $log->run('schedule_templates', 'DELETE FROM schedule_templates WHERE doctor_id = ? RETURNING id', [$doctor->id]);
        $log->run('schedule_exceptions', 'DELETE FROM schedule_exceptions WHERE doctor_id = ? RETURNING id', [$doctor->id]);
        // What the doctor kept for writing (WP-19): nobody else ever reads it.
        $log->run('doctor_templates', 'DELETE FROM doctor_templates WHERE doctor_id = ? RETURNING id', [$doctor->id]);
        $log->run('doctor_favourites', 'DELETE FROM doctor_favourites WHERE doctor_id = ? RETURNING id', [$doctor->id]);
        $this->emptySwapTexts($doctor->user_id, $log);
        $this->audit->audit('doctor.working_data_removed', $doctor, after: ['rule_key' => $run->ruleKey, 'rule_value' => $run->ruleValue]);

        DeleteApplicationFilesJob::queueFor($doctor->id, $files);
    }

    /** The door "mark as left" of the offers (decision 49): open for this doctor, and only for the time of the DELETE. */
    private function deleteOffers(string $doctorId, DoctorErasureLog $log): void
    {
        DB::select("SELECT set_config('dorodi.doctor_left', ?, true)", [$doctorId]);
        $log->run('doctor_fee_offers', 'DELETE FROM doctor_fee_offers WHERE doctor_id = ? RETURNING id', [$doctorId]);
        DB::select("SELECT set_config('dorodi.doctor_left', '', true)");
    }

    /** The request stays for the history of the shift; what the doctor typed, and what was answered about the doctor, goes. */
    private function emptySwapTexts(string $userId, DoctorErasureLog $log): void
    {
        $ours = array_column(SwapCloseReason::cases(), 'value');
        $marks = implode(', ', array_fill(0, count($ours), '?'));
        $log->run('duty_shift_swap_requests', "UPDATE duty_shift_swap_requests SET note = NULL,
                decided_reason = CASE WHEN decided_reason IN ({$marks}) THEN decided_reason WHEN status IN ('declined', 'closed') THEN ? END
            WHERE requested_by = ? AND (note IS NOT NULL OR decided_reason IS NOT NULL) RETURNING id", [...$ours, self::NO_REASON, $userId], 'anonymised');
    }
}
