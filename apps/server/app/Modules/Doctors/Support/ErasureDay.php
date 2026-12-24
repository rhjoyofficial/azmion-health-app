<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\DataRights\ErasureRun;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The day an application is erased, as the night jobs see it: the same Dhaka day the pages show (plan-WP-11 decision 11). The
 * day of a draft comes from ApplicationWindow, that of a rejected application from RejectionDays. An application is due in
 * the morning of that day, up to a day before its exact moment: whoever reads "erased on 9 July" finds it gone on 9 July.
 */
final class ErasureDay
{
    public const string DRAFT_RULE = 'doctors.draft_keep_days';

    public const string REJECTED_RULE = 'retention.doctor_applications.rejected_days';

    public const string OVERRIDE_RULE = 'doctors.application.retention_override';

    public function __construct(
        private readonly ApplicationWindow $window,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** The Dhaka day, "YYYY-MM-DD"; null when no such day runs. */
    public function of(Doctor $doctor): ?string
    {
        $rejection = RejectionDays::of($doctor->id, $this->settings);

        return $rejection === null ? $this->window->eraseOn($doctor) : DhakaTime::date($rejection->eraseAfter);
    }

    /**
     * The erasure that is due now, with the rule it follows for the deletion log; null when nothing is due.
     *
     * @param  string  $jobRunId  the run of the night job
     *
     * @throws LogicException when a rejection stands in no history: nobody can say its day, and somebody has to hear it
     */
    public function run(Doctor $doctor, string $jobRunId): ?ErasureRun
    {
        if ($doctor->status === DoctorStatus::Rejected->value && ! $this->hasRejection($doctor->id)) {
            throw new LogicException("doctor {$doctor->id} is rejected, and no line of the history says when");
        }
        $day = $this->of($doctor);
        if ($day === null || $day > DhakaTime::date($this->clock->now())) {
            return null;
        }
        if ($doctor->erase_after !== null) {
            return new ErasureRun('retention', self::OVERRIDE_RULE, $day, $jobRunId);
        }
        $rule = RejectionDays::of($doctor->id, $this->settings) === null ? self::DRAFT_RULE : self::REJECTED_RULE;

        return new ErasureRun('retention', $rule, (string) $this->settings->fresh($rule), $jobRunId);
    }

    private function hasRejection(string $doctorId): bool
    {
        return DB::table('doctor_status_history')->where('doctor_id', $doctorId)->where('to_status', DoctorStatus::Rejected->value)->exists();
    }
}
