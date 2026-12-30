<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Jobs;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\PrescriptionNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Every day: a medicine "until the next visit" does not end in silence (plan-WP-17 decision 37). `reminders.medicine_end_notice_days` before
 * its last day (CourseDays::visitOn) the patient's side is told to book. Each version is told once, so a day without a round loses nothing.
 */
final class TellVisitDueJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    public function handle(SettingsService $settings, PrescriptionNotices $notices, Clock $clock): void
    {
        $today = DhakaTime::date($clock->now());
        $most = $settings->int('reminders.medicine_max_days');
        $before = $settings->int('reminders.medicine_end_notice_days');
        $ids = DB::table('prescription_versions as v')->where('v.status', 'signed')
            // The index on the time of signing cuts it down first.
            ->whereRaw('v.signed_at >= (?::date - ?::integer - 1)::timestamptz', [$today, $most])
            ->whereRaw("(v.signed_at AT TIME ZONE 'Asia/Dhaka')::date + least(coalesce(v.follow_up_after_days, ?::integer), ?::integer) BETWEEN ?::date AND ?::date + ?::integer", [$most, $most, $today, $today, $before])
            ->whereExists(fn ($line) => $line->selectRaw('1')->from('prescription_items as i')->whereColumn('i.version_id', 'v.id')->where('i.until_next_visit', true))
            ->orderBy('v.id')->pluck('v.id');
        foreach ($ids as $id) {
            try {
                $version = PrescriptionVersion::query()->findOrFail((string) $id);
                $notices->visitDue(Prescription::query()->findOrFail($version->prescription_id), $version);
            } catch (Throwable $fault) {
                report($fault);
            }
        }
    }
}
