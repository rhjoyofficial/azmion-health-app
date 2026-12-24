<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\SeatRules;
use App\Modules\Doctors\Support\ShiftDesk;
use App\Modules\Doctors\Support\ShiftLock;
use App\Modules\Doctors\Support\ShiftSeats;
use App\Modules\Doctors\Support\SwapRequests;
use Illuminate\Support\Facades\Gate;

/**
 * Gives a doctor a seat (plan-WP-11 decisions 41, 42), on a draft or a published shift, also while it runs: somebody falls
 * ill at night. A supervisor may only add duty doctors to the shift they supervise.
 *
 * A shift has one supervisor. A new one takes the place of the old one in the same transaction, so a live shift is never
 * without. A duty doctor of the shift may become its supervisor; a seat that was ended is opened again.
 *
 * Planners may put themselves on a shift (somebody must be able to step in at night), but not while a swap or give-up
 * request is open on it: that would decide the request in their own favour (decision 45, 403 `own_record`). Nor do they
 * name another supervisor in their own place while the request for that seat is open: that would settle it by themselves.
 */
final class AddShiftMember
{
    public function __construct(
        private readonly ShiftDesk $desk,
        private readonly SeatRules $rules,
        private readonly ShiftSeats $seats,
        private readonly SwapRequests $requests,
        private readonly NotSelfRule $self,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem|StaleWrite */
    public function handle(User $actor, DutyShift $shift, string $doctorId, MemberRole $role, ?string $version, ?string $reason): DutyShiftMember
    {
        $reason = $this->desk->memberEditor($actor, $shift, $reason);
        if ($role === MemberRole::Supervisor) {
            $this->desk->planner($actor, (string) $reason, $shift);
        }
        $doctorId = strtolower($doctorId);

        return $this->desk->write(function () use ($actor, $shift, $doctorId, $role, $version, $reason): DutyShiftMember {
            ShiftLock::take($shift->id, $version, [$doctorId]);
            $shift = $this->desk->locked($shift);
            $this->desk->assertStillOpen($shift);

            $seat = DutyShiftMember::query()->where('duty_shift_id', $shift->id)->where('doctor_id', $doctorId)->first();
            $ended = $seat !== null && $seat->checked_out_at !== null;
            if ($seat !== null && ! $ended && ! ($role === MemberRole::Supervisor && $seat->role === MemberRole::DutyDoctor->value)) {
                throw ShiftDesk::refuse('already_on_shift', 422, 'doctor_id');
            }
            // Somebody took this doctor off a running shift: only a planner decides that they come back (ShiftSeats).
            if ($ended && Gate::forUser($actor)->denies('manage', $shift)) {
                throw ShiftDesk::refuse('seat_ended', 409, 'doctor_id');
            }
            if ($this->requests->isOpenOn($shift)) {
                $this->self->assertNotSelf($actor, $doctorId);
            }
            $this->rules->assertFits($actor, $doctorId, $role, $shift->speciality_id, $shift->starts_at, $shift->ends_at, $shift->id);

            $old = $role === MemberRole::Supervisor
                ? DutyShiftMember::query()->where('duty_shift_id', $shift->id)->where('role', MemberRole::Supervisor->value)->first()
                : null;
            if ($old !== null && $this->requests->isOpenFor($shift, $old->id)) {
                $this->self->assertNotSelf($actor, $old->doctor_id);
            }

            $gone = [];
            if ($role === MemberRole::Supervisor) {
                if ($seat !== null && $shift->isLive()) {
                    $this->requests->askAgain($shift, $seat->id); // the yes was for a duty doctor's seat
                }
                if ($old !== null) {
                    $this->seats->vacate($old, $actor, $reason);
                    $gone = [$old->doctor_id];
                }
            }

            $seat ??= new DutyShiftMember(['duty_shift_id' => $shift->id, 'doctor_id' => $doctorId, 'availability' => DutyAvailability::Off->value]);
            $before = $seat->exists ? ['role' => $seat->role, 'checked_out_at' => $seat->getOriginal('checked_out_at')] : [];
            $seat->forceFill(['role' => $role->value, 'checked_out_at' => null])->save();
            $this->audit->audit('duty_member.added', $seat, $before, ['doctor_id' => $doctorId, 'role' => $role->value, 'duty_shift_id' => $shift->id], $reason);

            if ($shift->isLive()) {
                $this->desk->reconcile([$doctorId, ...$gone]);
                $this->desk->tell($shift, [$doctorId], $before === [] || $ended ? 'doctor.shift_published' : 'doctor.shift_changed');
                $this->desk->tell($shift, $gone, 'doctor.shift_cancelled');
            }
            ShiftLock::touch($shift->id);

            return $seat->refresh();
        });
    }
}
