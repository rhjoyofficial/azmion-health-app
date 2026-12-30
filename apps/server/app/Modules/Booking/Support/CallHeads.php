<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\DhakaTime;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Support\BookedWith;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What the office's pages about calls say of the booking behind a consult (plan-WP-16, routes): number, doctor and time, as plain
 * values. No patient, no speciality and nothing of the form is in it: who reads numbers about a line needs none of them.
 *
 * @phpstan-type CallHead array{bookingId: string, number: string, doctorName: string|null, startsAt: CarbonImmutable|null}
 */
final class CallHeads
{
    /** A booking that nobody paid never had a consult that somebody could come into. */
    private const array NEVER_CALLED = [BookingStatus::PendingPayment, BookingStatus::Expired];

    public function __construct(private readonly BookedWith $with) {}

    /**
     * The consults of one Dhaka day, the soonest first, by cursor. "A doctor now" has no slot: it stands where its doctor came, and until
     * then where the patient came into the line.
     *
     * @param  string  $today  YYYY-MM-DD, when the request names no day
     * @return Paginated<CallHead>
     *
     * @throws InvalidListQuery 422
     */
    public function ofDay(Request $request, string $today): Paginated
    {
        $bookings = self::withMoment();
        if (! isset(((array) $request->query('filter'))['day'])) {
            self::onDay($bookings, $today);
        }
        $page = ListQuery::from($request)->filters(['day' => static fn (Builder $query, string $day) => self::onDay($query, self::day($day))])
            ->defaultSort('moment')->cursor($bookings);

        return new Paginated(array_values($this->heads($page->data)), $page->meta, $page->links);
    }

    /**
     * @param  list<string>  $bookingIds
     * @return array<string, CallHead> by booking id
     */
    public function ofMany(array $bookingIds): array
    {
        return $bookingIds === [] ? [] : $this->heads(array_values(Booking::query()->whereIn('id', $bookingIds)->select(['id', 'number', 'doctor_id'])
            ->selectRaw('coalesce(scheduled_start, (SELECT q.assigned_at FROM queue_entries q WHERE q.booking_id = bookings.id)) AS scheduled_start')->get()->all()));
    }

    /**
     * @param  list<Booking>  $bookings
     * @return array<string, CallHead>
     */
    private function heads(array $bookings): array
    {
        $doctors = $this->with->doctors(array_values(array_unique(array_filter(array_map(static fn (Booking $one): ?string => $one->doctor_id, $bookings)))));
        $heads = [];
        foreach ($bookings as $one) {
            $doctor = $doctors[$one->doctor_id] ?? null;
            $heads[$one->id] = [
                'bookingId' => $one->id, 'number' => $one->number,
                'doctorName' => ($doctor['name'] ?? null) === null ? null : trim($doctor['title'].' '.$doctor['name']), 'startsAt' => $one->scheduled_start,
            ];
        }

        return $heads;
    }

    /**
     * Both kinds as one table: `scheduled_start` is when the consult begins (of "a doctor now" the yes of its doctor, null without one),
     * `moment` is where it stands in a list and never null. Two halves and not one coalesce over a join, so each half uses its index.
     *
     * @return Builder<Booking>
     */
    private static function withMoment(): Builder
    {
        $never = array_map(static fn (BookingStatus $one): string => $one->value, self::NEVER_CALLED);
        $booked = DB::table('bookings as b')->whereNotNull('b.scheduled_start')->whereNotIn('b.status', $never)
            ->select(['b.id', 'b.number', 'b.doctor_id', 'b.scheduled_start', 'b.scheduled_start as moment']);
        $now = DB::table('queue_entries as q')->join('bookings as b', 'b.id', '=', 'q.booking_id')->whereNull('b.scheduled_start')->whereNotIn('b.status', $never)
            ->select(['b.id', 'b.number', 'b.doctor_id', 'q.assigned_at as scheduled_start'])->selectRaw('coalesce(q.assigned_at, q.entered_at) AS moment');

        return Booking::query()->fromSub($booked->unionAll($now), 'bookings');
    }

    private static function day(string $day): string
    {
        $parsed = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $part) === 1 && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);

        return $parsed ? $day : throw InvalidListQuery::filter('day', 'A day is YYYY-MM-DD.');
    }

    /** @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $bookings */
    private static function onDay(Builder $bookings, string $day): void
    {
        $bookings->where('moment', '>=', DhakaTime::dayStart($day))->where('moment', '<', DhakaTime::dayEnd($day));
    }
}
