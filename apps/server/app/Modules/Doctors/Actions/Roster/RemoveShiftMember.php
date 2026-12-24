<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\EmptySeats;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\ShiftDesk;
use App\Modules\Doctors\Support\ShiftLock;
use App\Modules\Doctors\Support\ShiftSeats;
use App\Modules\Doctors\Support\SwapRequests;
use App\Modules\Doctors\Support\WorkingSeats;
use App\Modules\Foundation\Support\PermissionKeys;

/**
 * Takes a doctor off a shift (plan-WP-11 decisions 42, 45). The supervisor of a published shift is never taken off, only
 * replaced (AddShiftMember). An open swap request of the seat ends with it, and the doctor's own times come back on sale.
 * When a supervisor takes off the last duty doctor who can work, operations are told; when operations do it, the page asked
 * them first.
 */
final class RemoveShiftMember
{
    public function __construct(
        private readonly ShiftDesk $desk,
        private readonly ShiftSeats $seats,
        private readonly SwapRequests $requests,
        private readonly NotSelfRule $self,
        private readonly WorkingSeats $working,
        private readonly EmptySeats $empty,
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

            // Their own open request is settled by somebody else, or withdrawn first (decision 45).
            if ($this->requests->isOpenFor($shift, $seat->id)) {
                $this->self->assertNotSelf($actor, $seat->doctor_id);
            }

            // Somebody who could not work was missing before, and operations know that already.
            $isLoss = $shift->isLive() && ! DoctorRows::staffHolds($actor, PermissionKeys::DOCTOR_ROSTER_MANAGE)
                && ! isset($this->working->problems(collect([$shift->load('members')]))[$seat->id]);

            $this->seats->vacate($seat, $actor, $reason);
            if ($shift->isLive()) {
                $this->desk->reconcile([$seat->doctor_id]);
                $this->desk->tell($shift, [$seat->doctor_id], 'doctor.shift_cancelled');
            }
            ShiftLock::touch($shift->id);
            $this->empty->tell($isLoss ? [['shiftId' => $shift->id, 'role' => $seat->role]] : []);
        });
    }
}
