<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Database\Casts\PgArray;
use App\Core\Time\Clock;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The seats of the running duty shifts as the instant queue sees them (plan-WP-12 decisions 34, 35, 38 and 39): which one is free,
 * which one it holds, how many doctors are there. Who may answer is asked of DoctorsOnDuty and of nobody else; the status of a seat is
 * changed through DutyAvailabilityPort and nowhere here.
 *
 * lock() and takeFree() belong inside the caller's transaction, before the booking and the entry (the lock order of the plan).
 */
final class DutySeats
{
    public function __construct(private readonly DoctorsOnDuty $onDuty, private readonly Clock $clock) {}

    /**
     * Locks the first free seat, longest without an offer first, and jumps over those another writer holds.
     *
     * @param  list<string>  $withoutDoctorIds
     */
    public function takeFree(ShiftKind $kind, array $withoutDoctorIds): ?DutySeat
    {
        $row = $this->onDuty->query($kind)
            ->when($withoutDoctorIds !== [], fn (Builder $query): Builder => $query->whereRaw('m.doctor_id <> ALL (?::uuid[])', [PgArray::literal($withoutDoctorIds)]))
            ->lock('FOR UPDATE OF m SKIP LOCKED')->first(['m.duty_shift_id', 'm.doctor_id']);

        // Written, not only locked, so that above READ COMMITTED the later of two writers fails and runs again.
        return $row === null ? null : $this->lock((string) $row->duty_shift_id, (string) $row->doctor_id);
    }

    /** Waits for the seat of this doctor on this shift and holds it. */
    public function lock(string $shiftId, string $doctorId): ?DutySeat
    {
        $row = DB::selectOne('UPDATE duty_shift_members SET updated_at = updated_at WHERE duty_shift_id = ?::uuid AND doctor_id = ?::uuid
            RETURNING id, duty_shift_id, doctor_id, availability', [$shiftId, $doctorId]);

        return $row === null ? null : new DutySeat((string) $row->id, (string) $row->duty_shift_id, (string) $row->doctor_id, DutyAvailability::from($row->availability));
    }

    /** May this doctor take a patient at this moment: on a shift that runs, switched on, approved, in date, with the role and the login? */
    public function mayTake(ShiftKind $kind, DutySeat $seat): bool
    {
        return $this->onDuty->query($kind)->where('m.id', $seat->id)->exists();
    }

    /** The turn of the next offer goes by this. */
    public function offered(DutySeat $seat): void
    {
        DB::update('UPDATE duty_shift_members SET last_assigned_at = ? WHERE id = ?::uuid', [self::text($this->clock->now()), $seat->id]);
    }

    /** @return list<string> the shifts of this kind that run now, by the clock and not by their status */
    public function runningShifts(ShiftKind $kind): array
    {
        $now = self::text($this->clock->now());

        return array_map(strval(...), array_column(DB::select(<<<'SQL'
            SELECT id FROM duty_shifts WHERE kind = ? AND published_at IS NOT NULL AND status IN ('planned','active')
               AND starts_at <= ?::timestamptz AND ends_at > ?::timestamptz ORDER BY starts_at, id
            SQL, [$kind->value, $now, $now]), 'id'));
    }

    /** When the next published shift of this kind begins. */
    public function nextStart(ShiftKind $kind): ?CarbonImmutable
    {
        $at = DB::scalar(<<<'SQL'
            SELECT min(starts_at) FROM duty_shifts WHERE kind = ? AND published_at IS NOT NULL AND status IN ('planned','active') AND starts_at > ?::timestamptz
            SQL, [$kind->value, self::text($this->clock->now())]);

        return is_string($at) ? CarbonImmutable::parse($at)->utc() : null;
    }

    /**
     * The doctors who are there: free, or with a patient. Whoever is away or off is not.
     *
     * @return list<string> doctor ids
     */
    public function present(ShiftKind $kind): array
    {
        return array_values(array_unique(array_merge(...array_values($this->presentByShift($kind)))));
    }

    /**
     * The same by shift, the shift that started first before the others. A shift where nobody is there is not in it.
     *
     * @return array<string, list<string>> doctor ids by shift id
     */
    public function presentByShift(ShiftKind $kind): array
    {
        $shifts = $this->runningShifts($kind);
        if ($shifts === []) {
            return [];
        }
        $there = array_fill_keys($shifts, []);
        foreach ($this->onDuty->now($kind) as $seat) {
            $there[$seat['shiftId']][] = $seat['doctorId'];
        }
        $busy = DB::table('duty_shift_members')->whereIn('duty_shift_id', $shifts)->where('role', MemberRole::DutyDoctor->value)
            ->where('availability', DutyAvailability::Busy->value)->whereNull('checked_out_at')->orderBy('id')->get(['duty_shift_id', 'doctor_id']);
        foreach ($busy as $seat) {
            $there[(string) $seat->duty_shift_id][] = (string) $seat->doctor_id;
        }

        return array_filter($there, static fn (array $doctors): bool => $doctors !== []);
    }

    /**
     * The seat of this doctor on the shift of this kind that runs now. There is one at most, also at the handover: the database refuses an
     * open seat on two shifts whose times overlap (duty_shift_members_one_place_guard, for new times duty_shifts_one_place_guard), and a
     * shift runs from its start up to its end, the end not counted, as those guards count it.
     *
     * @return array{shiftId: string, endsAt: CarbonImmutable, availability: DutyAvailability, isSupervisor: bool}|null
     */
    public function seatNow(ShiftKind $kind, string $doctorId): ?array
    {
        $shifts = $this->runningShifts($kind);
        $row = $shifts === [] ? null : DB::table('duty_shift_members as m')->join('duty_shifts as s', 's.id', '=', 'm.duty_shift_id')
            ->whereIn('m.duty_shift_id', $shifts)->where('m.doctor_id', $doctorId)->whereNull('m.checked_out_at')
            ->orderBy('s.starts_at')->orderBy('s.id')->first(['s.id', 's.ends_at', 'm.availability', 'm.role']);

        return $row === null ? null : [
            'shiftId' => (string) $row->id,
            'endsAt' => CarbonImmutable::parse($row->ends_at)->utc(),
            'availability' => DutyAvailability::from($row->availability),
            'isSupervisor' => $row->role === MemberRole::Supervisor->value,
        ];
    }

    /**
     * The logins of the supervisors of these shifts, for "patients wait and nobody is there".
     *
     * @param  list<string>  $shiftIds
     * @return list<string> user ids
     */
    public function supervisorsOf(array $shiftIds): array
    {
        return $shiftIds === [] ? [] : array_values(array_map(strval(...), DB::table('duty_shift_members as m')->join('doctors as d', 'd.id', '=', 'm.doctor_id')
            ->whereIn('m.duty_shift_id', $shiftIds)->where('m.role', MemberRole::Supervisor->value)->whereNull('m.checked_out_at')->whereNull('d.erased_at')
            ->orderBy('d.user_id')->pluck('d.user_id')->unique()->all()));
    }

    private static function text(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
