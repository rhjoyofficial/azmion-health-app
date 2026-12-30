<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftStatus;
use Illuminate\Support\Facades\DB;

/** Is this doctor the supervisor of a duty shift that runs now? Before and after the shift they are a doctor like every other. */
final class RunningSupervisor
{
    public function __construct(private readonly Clock $clock) {}

    public function is(string $doctorId): bool
    {
        $now = FreeSlots::text($this->clock->now());

        return DB::table('duty_shift_members as m')->join('duty_shifts as s', 's.id', '=', 'm.duty_shift_id')
            ->where('m.doctor_id', $doctorId)->where('m.role', MemberRole::Supervisor->value)->whereNull('m.checked_out_at')
            ->whereNotNull('s.published_at')->whereIn('s.status', [ShiftStatus::Planned->value, ShiftStatus::Active->value])
            ->where('s.starts_at', '<=', $now)->where('s.ends_at', '>', $now)->exists();
    }
}
