<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\DoctorsOnDuty;
use App\Modules\Doctors\Support\DutySeats;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The seat of a login on a shift of "a doctor now" that runs at this moment (plan-WP-12, route table 12b). The key says that somebody
 * may supervise; only the seat says that they supervise now. Whoever has none gets the 404 of an unknown id.
 *
 * @phpstan-type Seat array{shiftId: string, endsAt: CarbonImmutable, availability: DutyAvailability, isSupervisor: bool}
 */
final class DutyPost
{
    public function __construct(private readonly DutySeats $seats, private readonly DoctorsOnDuty $onDuty) {}

    /**
     * The seat of this doctor on the shift that runs now. There is one at most, also at the handover: the database refuses an open seat
     * on two shifts whose times overlap (duty_shift_members_one_place_guard, for new times duty_shifts_one_place_guard), and a shift runs
     * from its start up to its end, the end not counted, as those guards count it.
     *
     * @return Seat|null
     */
    public function of(string $doctorId): ?array
    {
        $shifts = $this->seats->runningShifts(ShiftKind::InstantGp);
        $row = $shifts === [] ? null : DB::table('duty_shift_members as m')->join('duty_shifts as s', 's.id', '=', 'm.duty_shift_id')
            ->whereIn('m.duty_shift_id', $shifts)->where('m.doctor_id', $doctorId)->whereNull('m.checked_out_at')
            ->orderBy('s.starts_at')->orderBy('s.id')->first(['s.id', 's.ends_at', 'm.availability', 'm.role']);

        return $row === null ? null : [
            'shiftId' => $row->id,
            'endsAt' => CarbonImmutable::parse($row->ends_at)->utc(),
            'availability' => DutyAvailability::from($row->availability),
            'isSupervisor' => $row->role === 'supervisor',
        ];
    }

    /**
     * Whoever supervises such a shift now, for every reading and every decision about the line.
     *
     * @return string the doctor behind the login
     */
    public function supervising(User $user): string
    {
        Gate::forUser($user)->authorize(BookingPermissions::QUEUE_ASSIGN);
        $doctorId = ApprovedDoctor::idOf($user);
        if ($doctorId === null || ($this->of($doctorId)['isSupervisor'] ?? false) === false) {
            throw new NotFoundHttpException;
        }

        return $doctorId;
    }

    /** An entry of the line as a supervisor names it. */
    public static function entry(string $entryId): QueueEntry
    {
        return (Str::isUuid($entryId) ? QueueEntry::query()->find($entryId) : null) ?? throw new NotFoundHttpException;
    }

    /**
     * The seats of the doctors who are there and hold neither an offer nor a patient.
     *
     * @return array<string, string> shift id by doctor id, longest without an offer first
     */
    public function free(): array
    {
        $free = array_column($this->onDuty->now(ShiftKind::InstantGp), 'shiftId', 'doctorId');

        return array_diff_key($free, array_flip(self::holding()));
    }

    /** @return list<string> the doctors who hold an offer or a patient */
    public static function holding(): array
    {
        return array_map(strval(...), array_column(DB::select(<<<'SQL'
            SELECT offered_doctor_id AS id FROM queue_entries WHERE status = 'offered'
            UNION SELECT assigned_doctor_id FROM queue_entries WHERE status = 'assigned'
            SQL), 'id'));
    }
}
