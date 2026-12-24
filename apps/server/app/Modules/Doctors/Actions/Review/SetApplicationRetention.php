<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\RejectionDays;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One rejected application decided otherwise than the settings say (plan-WP-11 decision 11): it may be sent again earlier,
 * be erased earlier, or be kept longer, never beyond the ceiling of years. The days are Dhaka days: "from 3 March" is its
 * first moment, today is now, and "erase on 3 March" is the night job of that morning (ErasureDay). Nothing is erased here:
 * the night job stays the one that erases, and it asks everything again.
 */
final class SetApplicationRetention
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly ReviewGuard $guard,
        private readonly NotSelfRule $notSelf,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $reapplyFrom  "YYYY-MM-DD"; null leaves that side as it is
     * @param  string|null  $eraseAfter  "YYYY-MM-DD"; null leaves that side as it is
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function handle(User $actor, string $doctorId, ?string $reapplyFrom, ?string $eraseAfter, string $reason, ?string $version): void
    {
        $this->guard->check($actor, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE);
        $reason = ReviewGuard::reason($reason);
        if ($reapplyFrom === null && $eraseAfter === null) {
            throw new DoctorProblem('retention_no_day', 422, namespace: 'doctors_admin');
        }

        DB::transaction(function () use ($actor, $doctorId, $reapplyFrom, $eraseAfter, $reason, $version): void {
            ETag::check('doctors', $doctorId, $version);
            $this->guard->stillHolds($actor, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE);
            $doctor = Doctor::query()->whereNull('erased_at')->where('status', '<>', DoctorStatus::Draft->value)->findOrFail($doctorId);
            $this->notSelf->assertNotSelf($actor, $doctorId);
            $days = RejectionDays::of($doctorId, $this->settings)
                ?? throw new DoctorProblem('application_not_rejected', 409, namespace: 'doctors_admin');

            $values = [];
            if ($reapplyFrom !== null) {
                $values['reapply_allowed_from'] = $this->reapplyFrom($reapplyFrom, $days);
            }
            if ($eraseAfter !== null) {
                $values['erase_after'] = $this->eraseAfter($eraseAfter, $days);
            }
            // A day to come back after the application is gone would be a promise nobody can keep.
            // Days, not moments: it goes in the night before its day begins for anybody (ErasureDay).
            if (DhakaTime::date($values['reapply_allowed_from'] ?? $days->reapplyFrom) >= DhakaTime::date($values['erase_after'] ?? $days->eraseAfter)) {
                throw new DoctorProblem('retention_erased_first', 422, 'erase_after', 'doctors_admin');
            }

            $before = ['reapply_allowed_from' => $doctor->reapply_allowed_from, 'erase_after' => $doctor->erase_after];
            $doctor->update([...$values, 'retention_override_by' => $actor->id, 'retention_override_reason' => $reason]);
            $this->audit->audit('doctor.application_retention_changed', $doctor, $before,
                ['reapply_allowed_from' => $doctor->reapply_allowed_from, 'erase_after' => $doctor->erase_after], $reason);
            ETag::touch('doctors', $doctorId);
        }, 3);
    }

    /** From today up to the day the setting gives: this makes it earlier, never later. */
    private function reapplyFrom(string $day, RejectionDays $days): CarbonImmutable
    {
        $now = $this->clock->now();
        $today = DhakaTime::date($now);
        if ($day < $today) {
            throw new DoctorProblem('retention_day_past', 422, 'reapply_allowed_from', 'doctors_admin');
        }
        $from = $day === $today ? $now : DhakaTime::dayStart($day);
        if ($from > $days->usualReapplyFrom) {
            throw new DoctorProblem('retention_only_earlier', 422, 'reapply_allowed_from', 'doctors_admin');
        }

        return $from;
    }

    /** The day itself, as the page shows it and as the night job keeps it. From tomorrow on: the job of today is over. */
    private function eraseAfter(string $day, RejectionDays $days): CarbonImmutable
    {
        if ($day <= DhakaTime::date($this->clock->now())) {
            throw new DoctorProblem('retention_day_past', 422, 'erase_after', 'doctors_admin');
        }
        $start = DhakaTime::dayStart($day);
        if ($start > $days->latestEraseAfter) {
            throw new DoctorProblem('retention_too_long', 422, 'erase_after', 'doctors_admin');
        }

        return $start;
    }
}
