<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Database\Casts\PgArray;
use App\Core\Time\Clock;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** The questions about bookings that are still to come and that more than one Action asks. Each stands in one place, here. */
final class UpcomingBookings
{
    /** plan-WP-12, "Data rights": how long after its start a confirmed booking that nobody closed still counts as coming. */
    private const int UNCLOSED_HOURS = 24;

    public function __construct(private readonly Clock $clock) {}

    /**
     * Has this person another booking whose time overlaps this slot (plan-WP-12 decision 13)? 10:00 to 10:30 and 10:15 to 10:45
     * clash, 10:00 to 10:30 and 10:30 to 11:00 do not. Only booked times count: a place in the instant line does not. The times
     * of a slot never change, so the slot needs no lock; the answer holds to the commit only under PersonGuard::hold().
     */
    public function clashes(string $personId, string $slotId, ?string $exceptBookingId = null): bool
    {
        return (bool) DB::scalar(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM slots t
                             JOIN bookings b ON b.person_id = ?::uuid AND b.status = ANY (?::text[]) AND b.scheduled_start < t.ends_at
                             JOIN slots s ON s.id = b.slot_id AND s.ends_at > t.starts_at
                            WHERE t.id = ?::uuid AND b.id IS DISTINCT FROM ?::uuid)
            SQL, [$personId, PgArray::literal(BookingStatus::AHEAD), $slotId, $exceptBookingId]);
    }

    /** Has this person a consult with this doctor that begins after this moment and was not called off? One that is over counts too. */
    public function hasWithDoctor(string $personId, string $doctorId, CarbonImmutable $after): bool
    {
        return Booking::query()->where('person_id', $personId)->where('doctor_id', $doctorId)->where('scheduled_start', '>', $after)
            ->whereIn('status', [...BookingStatus::AHEAD, BookingStatus::Completed->value])->exists();
    }

    /** How many bookings this login made that wait for a payment and may still be paid. */
    public function unpaidOf(string $userId): int
    {
        return Booking::query()->where('booked_by_user_id', $userId)->where('status', BookingStatus::PendingPayment->value)
            ->where('pay_by', '>', $this->clock->now())->count();
    }

    /** The person of the unpaid booking of this login that runs out first: there it can be paid or let go. Null without one. */
    public function personOfUnpaid(string $userId): ?string
    {
        return Booking::query()->where('booked_by_user_id', $userId)->where('status', BookingStatus::PendingPayment->value)
            ->where('pay_by', '>', $this->clock->now())->orderBy('pay_by')->orderBy('id')->value('person_id');
    }

    /**
     * From when may this login hold a time again, when it let $most or more of them go unpaid in the last 24 hours? Null: it may now.
     * Let go is what ran out, one the clean-up job has not reached included, and what the patient's side cancelled before it was
     * paid, whoever of the side did it. What the office or the system ended does not count, and neither does a booking that was
     * confirmed once: its step to "cancelled" did not come from "waits for payment".
     */
    public function mayHoldAgainAt(string $userId, int $most): ?CarbonImmutable
    {
        $now = $this->clock->now();
        // The limit is full until the $most-th latest of them is a day old.
        $at = DB::scalar(<<<'SQL'
            SELECT let_go.at
              FROM (SELECT b.pay_by AS at
                      FROM bookings b
                     WHERE b.booked_by_user_id = ?::uuid AND b.status IN ('expired', 'pending_payment') AND b.pay_by > ? AND b.pay_by <= ?
                     UNION ALL
                    SELECT h.changed_at
                      FROM bookings b
                      JOIN booking_status_history h ON h.booking_id = b.id
                     WHERE b.booked_by_user_id = ?::uuid AND b.status = 'cancelled' AND h.from_status = 'pending_payment' AND h.to_status = 'cancelled'
                       AND h.reason = 'patient_cancel' AND h.changed_at > ?) let_go
             ORDER BY let_go.at DESC OFFSET ?::int LIMIT 1
            SQL, [$userId, $now->subDay(), $now, $userId, $now->subDay(), $most - 1]);

        return is_string($at) ? CarbonImmutable::parse($at)->utc()->addDay() : null;
    }

    /**
     * Is a doctor still waiting for this person, or a time still held for them? A confirmed booking that nobody closed counts
     * until 24 hours after its start, so a forgotten one keeps nobody's account or child for ever. The other states end by a job
     * or by the doctor, and a call that runs counts whatever the hour.
     */
    public function hasAny(string $personId): bool
    {
        return $this->live($personId)->exists();
    }

    /** When the first of them starts; null without one, or when none has a time. */
    public function firstStart(string $personId): ?CarbonImmutable
    {
        return $this->live($personId)->whereNotNull('scheduled_start')->orderBy('scheduled_start')->orderBy('id')->first(['id', 'scheduled_start'])?->scheduled_start;
    }

    /** @return Builder<Booking> */
    private function live(string $personId): Builder
    {
        return Booking::query()->where('person_id', $personId)->whereIn('status', BookingStatus::AHEAD)
            ->where(fn (Builder $live) => $live->where('status', '<>', BookingStatus::Confirmed->value)
                ->orWhereNull('scheduled_start')
                ->orWhere('scheduled_start', '>', $this->clock->now()->subHours(self::UNCLOSED_HOURS)));
    }

    /**
     * The confirmed consults that start in this time, soonest first (for the reminders of WP-15).
     *
     * @param  list<string>  $columns  a clock that reads thousands of them each minute needs two
     * @return Collection<int, Booking>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to, array $columns = ['*']): Collection
    {
        return Booking::query()->where('status', BookingStatus::Confirmed->value)
            ->where(fn (Builder $query) => $query->where('scheduled_start', '>=', $from)->where('scheduled_start', '<', $to))
            ->orderBy('scheduled_start')->orderBy('id')->get($columns);
    }
}
