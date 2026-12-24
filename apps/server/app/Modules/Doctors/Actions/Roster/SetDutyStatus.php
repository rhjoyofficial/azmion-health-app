<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\SeatRules;
use App\Modules\Doctors\Support\ShiftDesk;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use stdClass;

/**
 * The doctor's own switch (plan-WP-11 decision 43): on duty, a short break, off. Only during an own published shift, by the
 * clock. `busy` belongs to the system.
 *
 * The `doctors` row is written first and everything is read after it. Suspension, expiry and leaving write that row and
 * then the seats, so either they wait for this switch and put the seat off, or this waits for them and reads the new
 * status. Going off asks nothing about the doctor: nobody is ever kept on duty.
 *
 * A doctor hidden from the patient list may go on duty (owner's answer D15 of 19 Dec 2026, decision 23): `is_hidden` is not
 * asked. See DoctorsOnDuty.
 */
final class SetDutyStatus
{
    public function __construct(
        private readonly DoctorConsentStatus $consent,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem */
    public function handle(User $user, DutyAvailability $wanted): DutyShiftMember
    {
        if ($wanted === DutyAvailability::Busy) {
            throw new InvalidArgumentException('Busy is set by the system only.');
        }
        Gate::forUser($user)->authorize(PermissionKeys::DUTY_STATUS_SET_OWN);

        return DB::transaction(function () use ($user, $wanted): DutyShiftMember {
            $doctor = DB::selectOne('UPDATE doctors SET updated_at = updated_at WHERE user_id = ? AND erased_at IS NULL
                RETURNING id, status, credentials_valid_until', [$user->id]) ?? throw ShiftDesk::refuse('not_on_shift');
            $seat = $this->seat((string) $doctor->id) ?? throw ShiftDesk::refuse('not_on_shift');

            $was = DutyAvailability::from($seat->availability);
            if ($was === $wanted) {
                return $seat;
            }
            if ($was === DutyAvailability::Busy) {
                throw ShiftDesk::refuse('in_consult');
            }
            if ($wanted !== DutyAvailability::Off) {
                $this->assertMayWork($user, $doctor, $seat);
            }
            if ($wanted === DutyAvailability::Away && $was !== DutyAvailability::Available) {
                throw ShiftDesk::refuse('not_on_duty');
            }

            if ($wanted === DutyAvailability::Available) {
                $seat->setAttribute('checked_in_at', $seat->checked_in_at ?? $this->clock->now());
            }
            $seat->transitionTo($wanted, null, $user);
            $this->audit->audit('duty_status.changed', $seat, ['availability' => $was->value], ['availability' => $wanted->value]);
            event(new DutyStatusChanged($seat->id, $was->value, $wanted->value));

            return $seat;
        }, 3);
    }

    /** The one seat of the doctor on a shift that runs now, locked. The shift is read after the lock. */
    private function seat(string $doctorId): ?DutyShiftMember
    {
        $now = $this->clock->now();
        $moment = $now->format('Y-m-d H:i:s.uP');
        $row = DB::selectOne(<<<'SQL'
            UPDATE duty_shift_members m SET updated_at = m.updated_at FROM duty_shifts s
             WHERE s.id = m.duty_shift_id AND m.doctor_id = ?::uuid AND m.checked_out_at IS NULL AND s.published_at IS NOT NULL
               AND s.status IN ('planned','active') AND s.starts_at <= ?::timestamptz AND s.ends_at > ?::timestamptz
            RETURNING m.id, m.duty_shift_id
            SQL, [$doctorId, $moment, $moment]);
        if ($row === null) {
            return null;
        }
        $shift = DutyShift::query()->whereKey($row->duty_shift_id)->first();
        $seat = DutyShiftMember::query()->whereKey($row->id)->whereNull('checked_out_at')->first();

        return $shift !== null && $shift->isRunningAt($now) ? $seat : null;
    }

    private function assertMayWork(User $user, stdClass $doctor, DutyShiftMember $seat): void
    {
        $approved = $doctor->status === DoctorStatus::Approved->value;
        $inDate = $doctor->credentials_valid_until !== null && (string) $doctor->credentials_valid_until >= DhakaTime::date($this->clock->now());
        if (! $approved || ! $inDate || ! SeatRules::holds($user->id, MemberRole::from($seat->role))) {
            throw ShiftDesk::refuse('duty_not_allowed');
        }
        if (! $this->consent->isCurrent((string) $doctor->id)) {
            throw new DoctorProblem('doctor_consent_required', 422, 'status', 'roster');
        }
    }
}
