<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\ShiftDesk;
use App\Modules\Doctors\Support\ShiftLock;
use App\Modules\Doctors\Support\SwapRequests;

/**
 * A published shift that has not started is called off (plan-WP-11 decision 40): it stays as `cancelled` with its seats, its
 * open swap requests end, the doctors are told and their free times come back.
 */
final class CancelShift
{
    public function __construct(
        private readonly ShiftDesk $desk,
        private readonly SwapRequests $requests,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem|StaleWrite */
    public function handle(User $actor, DutyShift $shift, ?string $version, string $reason): DutyShift
    {
        $reason = $this->desk->planner($actor, $reason, $shift);

        return $this->desk->write(function () use ($actor, $shift, $version, $reason): DutyShift {
            $doctorIds = ShiftLock::take($shift->id, $version);
            $shift = $this->desk->locked($shift);
            if ($shift->published_at === null) {
                throw ShiftDesk::refuse('not_published');
            }
            if ($shift->status === ShiftStatus::Cancelled->value) {
                throw ShiftDesk::refuse('shift_cancelled');
            }
            if ($this->desk->hasStarted($shift)) {
                throw ShiftDesk::refuse('shift_started');
            }

            $this->requests->closeForShift($shift->id, $actor);
            $shift->forceFill([
                'status' => ShiftStatus::Cancelled->value, 'cancelled_at' => $this->clock->now(), 'cancelled_by' => $actor->id, 'cancel_reason' => $reason,
            ])->save();
            $this->desk->reconcile($doctorIds);
            $this->audit->audit('duty_shift.cancelled', $shift, ['status' => ShiftStatus::Planned->value], ['status' => $shift->status], $reason);
            ShiftLock::touch($shift->id);
            $this->desk->tell($shift, $doctorIds, 'doctor.shift_cancelled');

            return $shift->refresh();
        });
    }
}
