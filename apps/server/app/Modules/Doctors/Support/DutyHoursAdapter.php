<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Payments\Contracts\ClosedShift;
use App\Modules\Payments\Contracts\DutyHours;
use App\Modules\Payments\Contracts\WorkedSeat;
use Carbon\CarbonImmutable;

/** Lends the hours of closed shifts to the money (plan-WP-13 decision 51). TickShifts has written when everybody went, and the rate. */
final readonly class DutyHoursAdapter implements DutyHours
{
    public function closedSince(CarbonImmutable $since, int $limit, ?string $after = null): array
    {
        return array_values(DutyShift::query()->where('status', ShiftStatus::Closed->value)->where('ends_at', '>', $since)
            ->when($after !== null, static fn ($query) => $query->where('id', '>', $after))->orderBy('id')->limit($limit)->pluck('id')->map(strval(...))->all());
    }

    public function of(string $shiftId): ?ClosedShift
    {
        $shift = DutyShift::query()->whereKey($shiftId)->where('status', ShiftStatus::Closed->value)->first();
        if ($shift === null || $shift->hourly_rate_taka === null) {
            return null;
        }
        $seats = [];
        foreach (DutyShiftMember::query()->where('duty_shift_id', $shift->id)->whereNotNull('checked_in_at')->whereNotNull('checked_out_at')->orderBy('doctor_id')->get() as $seat) {
            [$from, $to] = [CarbonImmutable::make($seat->checked_in_at), CarbonImmutable::make($seat->checked_out_at)];
            if ($from !== null && $to !== null) {
                $seats[] = new WorkedSeat($seat->doctor_id, $from, $to);
            }
        }

        return new ClosedShift($shift->id, $shift->starts_at, $shift->ends_at, $shift->hourly_rate_taka, $seats);
    }
}
