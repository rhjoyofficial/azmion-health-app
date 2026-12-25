<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\SwapCloseReason;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Doctors\Models\DutyShiftMember;
use Illuminate\Support\Facades\DB;

/**
 * Takes a doctor off a shift (plan-WP-11 decision 45, review F10). Who never switched on leaves no trace: the seat goes.
 * Who did has a duty history that nobody may delete, and pay is counted from it: that seat stays, off, as a duty doctor
 * seat with `checked_out_at`. A seat with that mark is over: SetDutyStatus and DoctorsOnDuty pass it by, it
 * keeps neither the own patients nor another shift away (SlotRule, SeatRules), and only a planner opens it again by adding
 * the doctor once more.
 *
 * The caller holds the calendars and the shift row (ShiftLock). The open request of the seat is closed first.
 */
final class ShiftSeats
{
    public function __construct(
        private readonly SwapRequests $requests,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem 409 `in_consult` while the doctor is with a patient */
    public function vacate(DutyShiftMember $seat, User $actor, ?string $reason): void
    {
        $this->requests->closeForMember($seat->id, $actor, SwapCloseReason::SeatRemoved);
        // Before the look at the history: a doctor who switches on at this moment is waited for and then seen.
        DB::update('UPDATE duty_shift_members SET updated_at = updated_at WHERE id = ?::uuid', [$seat->id]);
        $seat = DutyShiftMember::query()->whereKey($seat->id)->firstOrFail();
        if ($seat->availability === DutyAvailability::Busy->value) {
            throw ShiftDesk::refuse('in_consult');
        }

        $before = ['doctor_id' => $seat->doctor_id, 'role' => $seat->role, 'availability' => $seat->availability];
        if (! DB::table('duty_status_events')->where('duty_shift_member_id', $seat->id)->exists()) {
            $this->audit->audit('duty_member.removed', $seat, $before, reason: $reason);
            $seat->delete();

            return;
        }

        $was = $seat->availability;
        $seat->role = MemberRole::DutyDoctor->value;
        $seat->setAttribute('checked_out_at', $this->clock->now());
        if ($was === DutyAvailability::Off->value) {
            $seat->save();
        } else {
            $seat->transitionTo(DutyAvailability::Off, 'seat removed', $actor);
            event(new DutyStatusChanged($seat->id, $was, DutyAvailability::Off->value));
        }
        $this->audit->audit('duty_member.removed', $seat, $before, [
            'role' => $seat->role, 'availability' => $seat->availability, 'checked_out_at' => $seat->checked_out_at,
        ], $reason);
    }
}
