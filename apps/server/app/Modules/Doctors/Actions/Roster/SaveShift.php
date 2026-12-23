<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\SeatRules;
use App\Modules\Doctors\Support\ShiftDesk;
use App\Modules\Doctors\Support\ShiftLock;
use App\Modules\Doctors\Support\SwapRequests;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A new shift, always a draft, or another kind or other times for one that has not started (plan-WP-11 decisions 40, 41).
 * New times are asked against every doctor on it; on a published shift their free times follow and they are told.
 */
final class SaveShift
{
    public function __construct(
        private readonly ShiftDesk $desk,
        private readonly SeatRules $rules,
        private readonly SwapRequests $requests,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  DutyShift|null  $shift  null makes a new one
     * @param  string|null  $version  the version the page showed; not asked for a new shift
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function handle(User $actor, ?DutyShift $shift, ShiftKind $kind, ?string $specialityId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?string $version, string $reason): DutyShift
    {
        $reason = $this->desk->planner($actor, $reason, $shift);
        $this->assertTimes($startsAt, $endsAt);
        $specialityId = self::speciality($kind, $specialityId);
        $values = [
            'kind' => $kind->value, 'speciality_id' => $specialityId, 'rate_setting_key' => $kind->rateSettingKey(),
            'starts_at' => $startsAt->utc(), 'ends_at' => $endsAt->utc(),
        ];

        return $this->desk->write(fn (): DutyShift => $shift === null
            ? $this->create($actor, $values, $reason)
            : $this->change($actor, $shift, $values, $version, $reason));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function create(User $actor, array $values, string $reason): DutyShift
    {
        $shift = DutyShift::query()->create([...$values, 'status' => ShiftStatus::Planned->value, 'created_by' => $actor->id]);
        $this->audit->audit('duty_shift.created', $shift, after: $values, reason: $reason);

        return $shift;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function change(User $actor, DutyShift $shift, array $values, ?string $version, string $reason): DutyShift
    {
        $doctorIds = ShiftLock::take($shift->id, $version);
        $shift = $this->desk->locked($shift);
        if ($shift->status === ShiftStatus::Cancelled->value) {
            throw ShiftDesk::refuse('shift_cancelled');
        }
        // A draft never ran, whatever its hours say: it may be moved to a coming day.
        if ($shift->published_at !== null && $this->desk->hasStarted($shift)) {
            throw ShiftDesk::refuse('shift_started');
        }
        foreach (DutyShiftMember::query()->where('duty_shift_id', $shift->id)->orderBy('doctor_id')->get() as $member) {
            $this->rules->assertFits($actor, $member->doctor_id, MemberRole::from($member->role), $values['speciality_id'], $values['starts_at'], $values['ends_at'], $shift->id);
        }

        $before = array_intersect_key($shift->attributesToArray(), $values);
        $before = [...$before, 'starts_at' => $shift->starts_at, 'ends_at' => $shift->ends_at];
        $shift->forceFill($values);
        $changed = $shift->getDirty();
        $shift->save();
        $this->audit->audit('duty_shift.changed', $shift, array_intersect_key($before, $changed), array_intersect_key($values, $changed), $reason);
        if ($shift->isLive() && $changed !== []) {
            $this->desk->reconcile($doctorIds);
            $this->desk->tell($shift, $doctorIds, 'doctor.shift_changed');
            $this->requests->askAgain($shift);
        }
        ShiftLock::touch($shift->id);

        return $shift->refresh();
    }

    private function assertTimes(CarbonImmutable $startsAt, CarbonImmutable $endsAt): void
    {
        if ($startsAt <= $this->clock->now()) {
            throw ShiftDesk::refuse('start_in_past', 422, 'starts_at');
        }
        if ($endsAt <= $startsAt) {
            throw ShiftDesk::refuse('end_before_start', 422, 'ends_at');
        }
        if ($endsAt > $startsAt->addHours($this->settings->int('shifts.max_hours'))) {
            throw ShiftDesk::refuse('shift_too_long', 422, 'ends_at');
        }
    }

    /** Only the kind `speciality` names one, and it must be switched on. */
    private static function speciality(ShiftKind $kind, ?string $specialityId): ?string
    {
        if ($kind !== ShiftKind::Speciality) {
            return null;
        }
        if ($specialityId === null || ! DB::table('specialities')->where('id', $specialityId)->where('is_active', true)->exists()) {
            throw ShiftDesk::refuse('speciality_needed', 422, 'speciality_id');
        }

        return $specialityId;
    }
}
