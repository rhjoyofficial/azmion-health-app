<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Earnings;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\ClosedShift;
use App\Modules\Payments\Contracts\DutyHours;
use App\Modules\Payments\Contracts\WorkedSeat;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Support\Postings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The hours of a closed duty shift become money of the doctors who came (plan-WP-13 decision 51, P16): whole minutes between coming and going,
 * inside the shift, at the rate the shift carries, half up to whole taka. One row per doctor and shift, whoever runs this and how often.
 * It waits the same days as a consult, so there is time to object.
 */
final readonly class PayShift
{
    public function __construct(
        private DutyHours $hours,
        private Postings $postings,
        private SettingsService $settings,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /** @return int how many doctors got a row now */
    public function handle(string $shiftId): int
    {
        $shift = $this->hours->of($shiftId);
        if ($shift === null) {
            return 0;
        }

        $paid = 0;
        foreach ($shift->seats as $seat) {
            $paid += DB::transaction(fn (): int => $this->pay($shift, $seat), 3);
        }

        return $paid;
    }

    public static function minutes(ClosedShift $shift, WorkedSeat $seat): int
    {
        $from = max($shift->startsAt->getTimestamp(), $seat->from->getTimestamp());
        $to = min($shift->endsAt->getTimestamp(), $seat->to->getTimestamp());

        return max(0, intdiv($to - $from, 60));
    }

    private function pay(ClosedShift $shift, WorkedSeat $seat): int
    {
        if (DoctorEarning::query()->where('duty_shift_id', $shift->shiftId)->where('doctor_id', $seat->doctorId)->exists()) {
            return 0;
        }
        $minutes = self::minutes($shift, $seat);
        $taka = intdiv(2 * $minutes * $shift->hourlyRateTaka + 60, 120);
        $id = (string) Str::uuid7($this->clock->now());

        // Two at once write the same entry and the same row: one of them fails as a whole, and its next run finds the row.
        $entryId = $taka === 0 ? null : $this->postings->shiftPay($id, $seat->doctorId, $taka);
        $earning = DoctorEarning::query()->forceCreate([
            'id' => $id, 'doctor_id' => $seat->doctorId, 'kind' => 'shift', 'duty_shift_id' => $shift->shiftId, 'share_taka' => $taka, 'base_taka' => $taka,
            'earned_at' => $shift->endsAt, 'release_at' => $shift->endsAt->addDays($this->settings->int('payouts.earnings_hold_days')), 'posted_entry_id' => $entryId,
        ]);
        $this->audit->audit('doctor_earning.shift_paid', $earning, after: ['doctor_id' => $seat->doctorId, 'duty_shift_id' => $shift->shiftId, 'share_taka' => $taka, 'minutes_count' => $minutes]);

        return 1;
    }
}
