<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\ShiftDesk;
use App\Modules\Doctors\Support\ShiftLock;

/**
 * A draft goes with its seats (plan-WP-11 decision 40). No doctor ever saw it and it took no free time, so nobody is told.
 * A published shift is never deleted: CancelShift.
 */
final class DeleteDraftShift
{
    public function __construct(
        private readonly ShiftDesk $desk,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem|StaleWrite */
    public function handle(User $actor, DutyShift $shift, ?string $version, string $reason): void
    {
        $reason = $this->desk->planner($actor, $reason, $shift);
        $this->desk->write(function () use ($shift, $version, $reason): void {
            ShiftLock::take($shift->id, $version);
            $draft = $this->desk->locked($shift);
            if ($draft->published_at !== null) {
                throw ShiftDesk::refuse('already_published');
            }
            $this->audit->audit('duty_shift.deleted', $draft, [
                'kind' => $draft->kind, 'speciality_id' => $draft->speciality_id, 'starts_at' => $draft->starts_at, 'ends_at' => $draft->ends_at,
            ], reason: $reason);
            DutyShiftMember::query()->where('duty_shift_id', $draft->id)->delete();
            $draft->delete();
        });
    }
}
