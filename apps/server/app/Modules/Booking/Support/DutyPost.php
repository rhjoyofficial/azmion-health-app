<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\DoctorsOnDuty;
use App\Modules\Doctors\Support\DutySeats;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
     * The seat of this doctor on the shift that runs now (DutySeats::seatNow()).
     *
     * @return Seat|null
     */
    public function of(string $doctorId): ?array
    {
        return $this->seats->seatNow(ShiftKind::InstantGp, $doctorId);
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

    /** Who stands in this place of the line, when it is not over and is one of this shift. Whoever still waits belongs to every shift that runs. */
    public static function personInLine(string $entryId, string $shiftId): ?string
    {
        $entry = self::liveOf($shiftId)->whereKey($entryId)->first(['booking_id']);

        return $entry === null ? null : Booking::query()->findOrFail($entry->booking_id, ['id', 'person_id'])->person_id;
    }

    /** Is this booking still in the line, or with a doctor of this shift? */
    public static function isOfShift(string $bookingId, string $shiftId): bool
    {
        return self::liveOf($shiftId)->where('booking_id', $bookingId)->exists();
    }

    /** @return Builder<QueueEntry> */
    private static function liveOf(string $shiftId): Builder
    {
        return QueueEntry::query()->whereIn('status', [QueueStatus::Waiting->value, QueueStatus::Offered->value, QueueStatus::Assigned->value])
            ->where(static fn ($of) => $of->whereNull('duty_shift_id')->orWhere('duty_shift_id', $shiftId));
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
