<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Enums\ShiftStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who is on duty NOW: the one question the instant queue (WP-12) and an emergency ask (plan-WP-11 decisions 40 to 44).
 * A duty doctor of a live shift that is running by the clock, who has switched on, was not taken off, holds the role, is
 * approved, whose registration is in date and whose login is active. The housekeeping job plays no part: a stopped tick
 * neither keeps a doctor on duty nor keeps one off.
 *
 * Everything is asked again here, though suspension, expiry and leaving also switch the doctor off: a list that is one
 * step behind would call a doctor who may not answer.
 *
 * A doctor hidden from the patient list may work duty shifts (owner's answer D15 of 19 Dec 2026, decision 23), so
 * `is_hidden` is not asked. To change that answer: one line below, one in SetDutyStatus.
 */
final class DoctorsOnDuty
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * The seats, longest without an offer first. For the kind `speciality` name the speciality.
     *
     * @return list<array{memberId: string, shiftId: string, doctorId: string}>
     */
    public function now(ShiftKind $kind, ?string $specialityId = null): array
    {
        $rows = $this->query($kind, $specialityId)->get(['m.id', 'm.duty_shift_id', 'm.doctor_id'])->all();

        return array_values(array_map(fn (object $row): array => [
            'memberId' => (string) $row->id, 'shiftId' => (string) $row->duty_shift_id, 'doctorId' => (string) $row->doctor_id,
        ], $rows));
    }

    /** The same question for a caller that locks the row it takes: `->lock('FOR UPDATE OF m SKIP LOCKED')->first()`. */
    public function query(ShiftKind $kind, ?string $specialityId = null): Builder
    {
        $now = $this->clock->now();
        $moment = $now->format('Y-m-d H:i:s.uP');

        return DB::table('duty_shift_members as m')
            ->join('duty_shifts as s', 's.id', '=', 'm.duty_shift_id')
            ->join('doctors as d', 'd.id', '=', 'm.doctor_id')
            ->join('users as u', 'u.id', '=', 'd.user_id')
            ->where('s.kind', $kind->value)
            // Without a speciality the kind `speciality` finds nobody, never somebody of another field.
            ->when($kind === ShiftKind::Speciality, fn (Builder $q) => $q->where('s.speciality_id', $specialityId)
                ->whereExists(fn (Builder $held) => $held->selectRaw('1')->from('doctor_specialities as l')
                    ->whereColumn('l.doctor_id', 'm.doctor_id')->whereColumn('l.speciality_id', 's.speciality_id')))
            ->whereNotNull('s.published_at')
            ->whereIn('s.status', [ShiftStatus::Planned->value, ShiftStatus::Active->value])
            ->where('s.starts_at', '<=', $moment)
            ->where('s.ends_at', '>', $moment)
            ->where('m.role', MemberRole::DutyDoctor->value)
            ->where('m.availability', DutyAvailability::Available->value)
            ->whereNull('m.checked_out_at')
            ->where('d.status', DoctorStatus::Approved->value)
            ->whereNull('d.erased_at')
            ->where('d.credentials_valid_until', '>=', DhakaTime::date($now))
            ->where('u.status', 'active')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('user_roles as g')->join('roles as r', 'r.id', '=', 'g.role_id')
                ->whereColumn('g.user_id', 'd.user_id')->where('r.code', MemberRole::DutyDoctor->roleCode())->whereNull('g.revoked_at'))
            ->orderByRaw('m.last_assigned_at ASC NULLS FIRST, m.id');
    }
}
