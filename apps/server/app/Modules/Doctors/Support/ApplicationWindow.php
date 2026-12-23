<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * When an application may be changed and sent (plan-WP-11 decision 11, R8 (1)): a draft and one that was sent back at any
 * time, a rejected one from the day the doctor may apply again. The Policy, the page and every Action ask here; an Action
 * asks again under the lock of the `doctors` row.
 */
final class ApplicationWindow
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    public function isEditable(Doctor $doctor): bool
    {
        if ($doctor->erased_at !== null) {
            return false;
        }
        if ($doctor->status === DoctorStatus::Rejected->value) {
            $from = $this->reapplyFrom($doctor);

            return $from !== null && $this->clock->now()->greaterThanOrEqualTo($from);
        }

        return in_array($doctor->status, [DoctorStatus::Draft->value, DoctorStatus::ChangesRequested->value], true);
    }

    /** From when a rejected doctor may apply again; null in every other status, and when nobody wrote down the rejection. */
    public function reapplyFrom(Doctor $doctor): ?CarbonImmutable
    {
        if ($doctor->status !== DoctorStatus::Rejected->value) {
            return null;
        }

        return CarbonImmutable::make($doctor->reapply_allowed_from)
            ?? $this->rejectedAt($doctor)?->addDays($this->settings->int('doctors.reapply_after_days'));
    }

    /** The moment of the newest rejection. */
    public function rejectedAt(Doctor $doctor): ?CarbonImmutable
    {
        $at = DB::table('doctor_status_history')->where('doctor_id', $doctor->id)
            ->where('to_status', DoctorStatus::Rejected->value)->max('changed_at');

        return is_string($at) ? CarbonImmutable::parse($at)->utc() : null;
    }

    /**
     * The Dhaka day an application nobody touches is erased; null when no such day runs. Every save moves it. The page and the
     * night job (ErasureDay) both ask here, so the setting is read fresh: a day that was just moved erases nobody.
     */
    public function eraseOn(Doctor $doctor): ?string
    {
        if (! in_array($doctor->status, [DoctorStatus::Draft->value, DoctorStatus::ChangesRequested->value], true)) {
            return null;
        }

        return DhakaTime::date($doctor->updated_at->addDays((int) $this->settings->fresh('doctors.draft_keep_days')));
    }
}
