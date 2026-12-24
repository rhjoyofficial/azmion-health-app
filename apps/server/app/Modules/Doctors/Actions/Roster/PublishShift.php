<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Events\ShiftPublished;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\FreeTimes;
use App\Modules\Doctors\Support\SeatRules;
use App\Modules\Doctors\Support\ShiftDesk;
use App\Modules\Doctors\Support\ShiftLock;
use Illuminate\Support\Facades\DB;

/**
 * From now on the shift counts (plan-WP-11 decisions 40 to 42): one supervisor and at least one duty doctor, each asked
 * again under the locks. The doctors' free times inside it leave the shop, and the planner says yes to that first. A time
 * a patient holds or has booked refuses the publish.
 */
final class PublishShift
{
    public function __construct(
        private readonly ShiftDesk $desk,
        private readonly SeatRules $rules,
        private readonly FreeTimes $freeTimes,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  bool  $confirm  the planner saw how many free times go
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function handle(User $actor, DutyShift $shift, bool $confirm, ?string $version, string $reason): DutyShift
    {
        $reason = $this->desk->planner($actor, $reason, $shift);

        return $this->desk->write(function () use ($actor, $shift, $confirm, $version, $reason): DutyShift {
            $doctorIds = ShiftLock::take($shift->id, $version);
            $shift = $this->desk->locked($shift);
            $this->assertReady($actor, $shift);
            $removed = $this->freeTimes->inside($shift);
            if (! $confirm && $removed !== []) {
                throw new DoctorProblem('confirm_free_times', 422, 'confirm', 'roster', ['freeTimesRemoved' => $removed]);
            }

            $shift->forceFill(['published_at' => $this->clock->now(), 'published_by' => $actor->id])->save();
            $this->desk->reconcile($doctorIds);
            $this->audit->audit('duty_shift.published', $shift, after: [
                'published_at' => $shift->published_at, 'starts_at' => $shift->starts_at, 'ends_at' => $shift->ends_at,
                'member_count' => count($doctorIds), 'free_times_removed_count' => array_sum(array_column($removed, 'count')),
            ], reason: $reason);
            ShiftLock::touch($shift->id);
            event(new ShiftPublished($shift->id));
            $this->desk->tell($shift, $doctorIds, 'doctor.shift_published');

            return $shift->refresh();
        });
    }

    private function assertReady(User $actor, DutyShift $shift): void
    {
        if ($shift->published_at !== null || $shift->status !== ShiftStatus::Planned->value) {
            throw ShiftDesk::refuse('already_published');
        }
        if ($this->desk->hasStarted($shift)) {
            throw ShiftDesk::refuse('shift_started');
        }
        // Copied weeks and later changes of the settings pass here too.
        if ($shift->ends_at > $shift->starts_at->addHours($this->settings->int('shifts.max_hours'))) {
            throw ShiftDesk::refuse('shift_too_long', 422, 'ends_at');
        }
        if ($shift->speciality_id !== null && ! DB::table('specialities')->where('id', $shift->speciality_id)->where('is_active', true)->exists()) {
            throw ShiftDesk::refuse('speciality_needed', 422, 'speciality_id');
        }

        $members = DutyShiftMember::query()->where('duty_shift_id', $shift->id)->orderBy('doctor_id')->get();
        if ($members->where('role', MemberRole::Supervisor->value)->count() !== 1) {
            throw ShiftDesk::refuse('supervisor_needed', 422);
        }
        if ($members->where('role', MemberRole::DutyDoctor->value)->isEmpty()) {
            throw ShiftDesk::refuse('duty_doctor_needed', 422);
        }
        foreach ($members as $member) {
            $this->rules->assertFits($actor, $member->doctor_id, MemberRole::from($member->role), $shift->speciality_id, $shift->starts_at, $shift->ends_at, $shift->id);
        }
    }
}
