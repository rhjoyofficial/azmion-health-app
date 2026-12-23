<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\ShiftDesk;
use App\Modules\Doctors\Support\ShiftLock;
use App\Modules\Doctors\Support\ShiftSeats;

/**
 * Takes a doctor off a shift (plan-WP-11 decisions 42, 45). The supervisor of a published shift is never taken off, only
 * replaced (AddShiftMember). An open swap request of the seat ends with it, and the doctor's own times come back on sale.
 */
final class RemoveShiftMember
{
    public function __construct(
        private readonly ShiftDesk $desk,
        private readonly ShiftSeats $seats,
    ) {}

    /** @throws DoctorProblem|StaleWrite */
    public function handle(User $actor, DutyShift $shift, DutyShiftMember $member, ?string $version, ?string $reason): void
    {
        $reason = $this->desk->memberEditor($actor, $shift, $reason, $member);
        $this->desk->write(function () use ($actor, $shift, $member, $version, $reason): void {
            ShiftLock::take($shift->id, $version);
            $shift = $this->desk->locked($shift);
            $this->desk->assertStillOpen($shift);
            // The version matched, so the seat of the page is there; a seat that has ended is not taken off twice.
            $seat = DutyShiftMember::query()->whereKey($member->id)->where('duty_shift_id', $shift->id)->whereNull('checked_out_at')->first()
                ?? throw new StaleWrite;
            if ($shift->isLive() && $seat->role === MemberRole::Supervisor->value) {
                throw ShiftDesk::refuse('supervisor_needed');
            }

            $this->seats->vacate($seat, $actor, $reason);
            if ($shift->isLive()) {
                $this->desk->reconcile([$seat->doctor_id]);
                $this->desk->tell($shift, [$seat->doctor_id], 'doctor.shift_cancelled');
            }
            ShiftLock::touch($shift->id);
        });
    }
}
