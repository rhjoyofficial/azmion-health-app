<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\DutySeats;
use Illuminate\Support\Facades\DB;

/**
 * Which shift answers a dangerous value, and who is on it now (plan-WP-18 decisions 30 to 32). The shift is one of "a doctor now"
 * (ASSUMPTION A6, for the medical lead); of several the one that started last. A shift where nobody is there is no shift: the alert would
 * wait for nobody.
 */
final readonly class DutyRoster
{
    private const ShiftKind KIND = ShiftKind::InstantGp;

    public function __construct(private DutySeats $seats) {}

    public function shiftNow(): ?string
    {
        return array_key_last($this->seats->presentByShift(self::KIND));
    }

    /** @return list<User> the doctors who are there now, on the shift that would get an alert at this moment */
    public function doctorsNow(): array
    {
        $shifts = $this->seats->presentByShift(self::KIND);
        $doctorIds = $shifts === [] ? [] : $shifts[array_key_last($shifts)];

        return $doctorIds === [] ? [] : array_values(User::query()->where('status', 'active')
            ->whereIn('id', DB::table('doctors')->whereIn('id', $doctorIds)->whereNull('erased_at')->select('user_id'))->orderBy('id')->get()->all());
    }

    /** @return list<string> the shifts that run now, with somebody there or not */
    public function runningShifts(): array
    {
        return $this->seats->runningShifts(self::KIND);
    }

    /** Null: this login is no approved doctor, or has no seat now. A doctor who is away for a moment is still on duty. */
    public function seatOf(User $user): ?DeskSeat
    {
        $doctorId = ApprovedDoctor::idOf($user);
        $seat = $doctorId === null ? null : $this->seats->seatNow(self::KIND, $doctorId);
        if ($doctorId === null || $seat === null || (! $seat['isSupervisor'] && $seat['availability'] === DutyAvailability::Off)) {
            return null;
        }

        return new DeskSeat($doctorId, $seat['shiftId'], $seat['isSupervisor']);
    }
}
