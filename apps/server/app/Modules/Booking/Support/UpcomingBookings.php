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

    /** How many bookings this login made that wait for a payment and may still be paid. */
    public function unpaidOf(string $userId): int
    {
        return Booking::query()->where('booked_by_user_id', $userId)->where('status', BookingStatus::PendingPayment->value)
            ->where('pay_by', '>', $this->clock->now())->count();
    }

    /** How many bookings of this login ran out unpaid in the last 24 hours, one the clean-up job has not reached included. */
    public function lapsedOf(string $userId): int
    {
        $now = $this->clock->now();

        return Booking::query()->where('booked_by_user_id', $userId)
            ->whereIn('status', [BookingStatus::Expired->value, BookingStatus::PendingPayment->value])
            ->where('pay_by', '>', $now->subDay())->where('pay_by', '<=', $now)->count();
    }

    /**
     * Is a doctor still waiting for this person, or a time still held for them? A confirmed booking that nobody closed counts
     * until 24 hours after its start, so a forgotten one keeps nobody's account or child for ever. The other states end by a job
     * or by the doctor, and a call that runs counts whatever the hour.
     */
    public function hasAny(string $personId): bool
    {
        return Booking::query()->where('person_id', $personId)->whereIn('status', BookingStatus::AHEAD)
            ->where(fn (Builder $live) => $live->where('status', '<>', BookingStatus::Confirmed->value)
                ->orWhereNull('scheduled_start')
                ->orWhere('scheduled_start', '>', $this->clock->now()->subHours(self::UNCLOSED_HOURS)))->exists();
    }

    /**
     * The confirmed consults that start in this time, soonest first (for the reminders of WP-15).
     *
     * @return Collection<int, Booking>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Booking::query()->where('status', BookingStatus::Confirmed->value)
            ->where(fn (Builder $query) => $query->where('scheduled_start', '>=', $from)->where('scheduled_start', '<', $to))
            ->orderBy('scheduled_start')->orderBy('id')->get();
    }
}
