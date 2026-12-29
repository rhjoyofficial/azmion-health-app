<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Who may sit on a duty shift (plan-WP-11 decision 42): the role of the seat, an approved application, a registration that
 * lasts to the shift's last day in Dhaka, for a duty doctor the speciality of the shift, no other shift and no held or
 * booked time in those hours. Asked under the doctor's calendar lock when a seat is given, when the shift changes and at
 * publish.
 *
 * Operations read the whole reason and the times. A supervisor is a colleague: they learn that this doctor has another shift
 * (`shift_overlap`) or patients (`slot_clash`) in the hours of this shift, without a time, a place or a name, and for every
 * other reason only that the doctor cannot be chosen: never about a registration or a status (privacy review M4).
 */
final class SeatRules
{
    /**
     * The first reason that stands in the way, or null. $exceptShiftId: the shift the seat belongs to.
     *
     * @param  string|null  $specialityId  the speciality of the shift; null for the kinds that name none
     */
    public function refusal(string $doctorId, MemberRole $role, ?string $specialityId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?string $exceptShiftId = null): ?SeatRefusal
    {
        $doctor = DB::table('doctors')->where('id', $doctorId)->first(['user_id', 'status', 'erased_at', 'credentials_valid_until']);
        if ($doctor === null || $doctor->status !== DoctorStatus::Approved->value || $doctor->erased_at !== null) {
            return new SeatRefusal($doctorId, SeatRefusal::NOT_APPROVED);
        }
        $lastDay = self::lastDay($endsAt);
        if ($doctor->credentials_valid_until === null || (string) $doctor->credentials_valid_until < $lastDay) {
            return new SeatRefusal($doctorId, SeatRefusal::CREDENTIALS_END);
        }
        if (! self::holds((string) $doctor->user_id, $role)) {
            return new SeatRefusal($doctorId, SeatRefusal::ROLE_MISSING);
        }
        // The queue sends the patients of that speciality to the duty doctors; the supervisor only looks after the shift.
        if ($specialityId !== null && $role === MemberRole::DutyDoctor
            && ! DB::table('doctor_specialities')->where('doctor_id', $doctorId)->where('speciality_id', $specialityId)->exists()) {
            return new SeatRefusal($doctorId, SeatRefusal::SPECIALITY_MISSING);
        }

        $window = [self::moment($startsAt), self::moment($endsAt)];
        $shifts = DB::select(<<<'SQL'
            SELECT s.starts_at, s.ends_at, s.status FROM duty_shift_members m JOIN duty_shifts s ON s.id = m.duty_shift_id
             WHERE m.doctor_id = ?::uuid AND m.checked_out_at IS NULL AND s.status <> ? AND s.id IS DISTINCT FROM ?::uuid
               AND tstzrange(s.starts_at, s.ends_at) && tstzrange(?::timestamptz, ?::timestamptz) ORDER BY s.starts_at
            SQL, [$doctorId, ShiftStatus::Cancelled->value, $exceptShiftId, ...$window]);
        if ($shifts !== []) {
            return new SeatRefusal($doctorId, SeatRefusal::SHIFT_OVERLAP, self::times($shifts));
        }
        $slots = DB::select(<<<'SQL'
            SELECT starts_at, ends_at, status FROM slots
             WHERE doctor_id = ?::uuid AND status IN ('held','booked') AND during && tstzrange(?::timestamptz, ?::timestamptz) ORDER BY starts_at
            SQL, [$doctorId, ...$window]);

        return $slots === [] ? null : new SeatRefusal($doctorId, SeatRefusal::SLOT_CLASH, self::times($slots));
    }

    /** @throws DoctorProblem 422, in the words the reader may have */
    public function assertFits(User $actor, string $doctorId, MemberRole $role, ?string $specialityId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?string $exceptShiftId = null): void
    {
        $refusal = $this->refusal($doctorId, $role, $specialityId, $startsAt, $endsAt, $exceptShiftId);
        if ($refusal !== null) {
            throw self::problem($actor, $refusal);
        }
    }

    public static function problem(User $actor, SeatRefusal $refusal): DoctorProblem
    {
        if (DoctorRows::staffHolds($actor, PermissionKeys::DOCTOR_ROSTER_MANAGE)) {
            return new DoctorProblem($refusal->reason, 422, 'doctor_id', 'roster', ['doctorId' => $refusal->doctorId, 'times' => $refusal->times]);
        }
        $aboutTimes = in_array($refusal->reason, [SeatRefusal::SHIFT_OVERLAP, SeatRefusal::SLOT_CLASH], true);

        return new DoctorProblem($aboutTimes ? $refusal->reason : 'doctor_not_available', 422, 'doctor_id', 'roster');
    }

    /** The Dhaka day a registration has to last to. A shift that ends at midnight has its last day before that midnight. */
    public static function lastDay(CarbonImmutable $endsAt): string
    {
        return DhakaTime::date($endsAt->subMicrosecond());
    }

    /** An active grant of the role this seat asks for. */
    public static function holds(string $userId, MemberRole $role): bool
    {
        return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $userId)->where('roles.code', $role->roleCode())->whereNull('user_roles.revoked_at')->exists();
    }

    private static function moment(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<array{startsAt: string, endsAt: string, status: string}>
     */
    private static function times(array $rows): array
    {
        $iso = fn (string $at): string => DhakaTime::toDhaka(CarbonImmutable::parse($at))->toIso8601String();

        return array_values(array_map(fn (stdClass $row): array => [
            'startsAt' => $iso($row->starts_at), 'endsAt' => $iso($row->ends_at), 'status' => (string) $row->status,
        ], $rows));
    }
}
