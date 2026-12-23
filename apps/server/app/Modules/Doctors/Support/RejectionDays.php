<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The days of one rejected application (plan-WP-11 decision 11): when the person may send it again and when it is erased.
 * Two settings say it, one application may be decided otherwise, and the ceiling of years stands above both.
 */
final readonly class RejectionDays
{
    private function __construct(
        public CarbonImmutable $rejectedAt,
        public CarbonImmutable $reapplyFrom,
        public CarbonImmutable $eraseAfter,
        /** Nobody can keep it longer than this. */
        public CarbonImmutable $latestEraseAfter,
        /** The day the setting alone gives for a new application. */
        public CarbonImmutable $usualReapplyFrom,
    ) {}

    /** Null when the doctor is not rejected, is erased, or has no history of the rejection. */
    public static function of(string $doctorId, SettingsService $settings): ?self
    {
        $row = DB::table('doctors as d')->where('d.id', $doctorId)->where('d.status', 'rejected')->whereNull('d.erased_at')
            ->select(['d.reapply_allowed_from', 'd.erase_after'])
            ->selectSub(DB::table('doctor_status_history as h')->whereColumn('h.doctor_id', 'd.id')->where('h.to_status', 'rejected')->selectRaw('max(h.changed_at)'), 'rejected_at')
            ->first();
        if ($row === null || $row->rejected_at === null) {
            return null;
        }
        $rejectedAt = CarbonImmutable::parse($row->rejected_at)->utc();
        $latest = $rejectedAt->addYearsNoOverflow((int) $settings->fresh('retention.doctor_applications.max_keep_years'));
        $usual = $rejectedAt->addDays((int) $settings->fresh('doctors.reapply_after_days'));
        $erase = $row->erase_after === null
            ? $rejectedAt->addDays((int) $settings->fresh('retention.doctor_applications.rejected_days'))
            : CarbonImmutable::parse($row->erase_after)->utc();

        return new self(
            $rejectedAt,
            $row->reapply_allowed_from === null ? $usual : CarbonImmutable::parse($row->reapply_allowed_from)->utc(),
            $erase->min($latest),
            $latest,
            $usual,
        );
    }
}
