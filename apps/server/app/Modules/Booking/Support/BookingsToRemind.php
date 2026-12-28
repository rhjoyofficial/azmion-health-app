<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Database\Casts\PgArray;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Support\DoctorDisplayName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The bookings the reminders ask about (plan-WP-15 decision 12), always many at once: how many there are changes the size of an
 * answer and never the number of statements. Read from the booking in the minute it is needed, so a move or a cancel has nothing to
 * tell the reminders.
 */
final class BookingsToRemind
{
    public function __construct(
        private readonly UpcomingBookings $upcoming,
        private readonly PersonSide $side,
        private readonly PersonAccess $people,
        private readonly BookingAccess $access,
        private readonly DoctorDisplayName $doctors,
    ) {}

    /** @return list<BookingMoment> the confirmed ones that start from $from on and before $to, soonest first */
    public function starting(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->moments(array_values($this->upcoming->between($from, $to, ['id', 'scheduled_start', 'doctor_out_since'])->whereNull('doctor_out_since')->all()));
    }

    /**
     * Locks these bookings to the end of the transaction and says how they stand now: a cancel or a move waits until they were told,
     * and what was cancelled or moved before is seen here. One whose doctor cannot come is left out: its people heard that, and a
     * reminder would say the opposite.
     *
     * @param  list<string>  $ids
     * @return list<BookingToRemind>
     */
    public function hold(array $ids): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a lock on bookings lives in a transaction');
        }
        $bookings = Booking::query()->whereIn('id', $ids)->where('status', BookingStatus::Confirmed->value)->whereNotNull('scheduled_start')
            ->whereNull('doctor_out_since')->orderBy('id')->sharedLock()->get()->all();
        $bookings = array_values($bookings);
        if ($bookings === []) {
            return [];
        }

        $sides = $this->side->ofMany(array_values(array_unique(array_column($bookings, 'person_id'))), Scope::Bookings);
        $users = User::query()->whereIn('id', array_unique(array_merge(...array_values($sides))))->get()->keyBy('id');
        $pairs = [];
        foreach ($bookings as $booking) {
            foreach ($sides[$booking->person_id] as $userId) {
                $pairs[] = [$users[$userId], $booking];
            }
        }
        $told = [];
        foreach ($this->access->areHiddenFrom($pairs) as $place => $isHidden) {
            if (! $isHidden) {
                $told[$pairs[$place][1]->id][] = $pairs[$place][0];
            }
        }
        // What was read about who may see whom does not live on to the next batch.
        $this->people->forget();

        $own = DB::table('persons')->whereIn('id', array_keys($sides))->pluck('user_id', 'id');
        $logins = DB::table('doctors')->whereIn('id', array_filter(array_column($bookings, 'doctor_id')))->pluck('user_id', 'id');
        $names = $this->doctors->namesFor(array_values(array_filter($logins->all())));

        return array_map(function (BookingMoment $moment, Booking $booking) use ($told, $own, $logins, $names): BookingToRemind {
            $side = $told[$booking->id] ?? [];
            // Not RuleSnapshot, which throws: one booking without its rules may not keep the others from their reminder.
            $lastHours = $booking->rules['lastHours'] ?? null;

            return new BookingToRemind(
                $moment, $booking->person_id, is_int($lastHours) ? $lastHours : null, $names[$logins[$booking->doctor_id] ?? ''] ?? '',
                $side, BookingNotices::whoIsTexted($own[$booking->person_id] ?? null, $booking->booked_by_user_id, array_column($side, 'id')),
            );
        }, $this->moments($bookings), $bookings);
    }

    /**
     * @param  list<Booking>  $bookings
     * @return list<BookingMoment> in the same order
     */
    private function moments(array $bookings): array
    {
        $facts = [];
        foreach ($bookings === [] ? [] : DB::select(<<<'SQL'
            SELECT asked.id, (SELECT min(step.changed_at) FROM booking_status_history step WHERE step.booking_id = asked.id AND step.to_status = 'confirmed') AS confirmed_at,
                   (SELECT count(*) FROM booking_moves move WHERE move.booking_id = asked.id) AS moves
              FROM unnest(?::uuid[]) AS asked (id)
            SQL, [PgArray::literal(array_column($bookings, 'id'))]) as $row) {
            $facts[$row->id] = $row;
        }

        return array_map(fn (Booking $booking): BookingMoment => new BookingMoment(
            $booking->id,
            $booking->scheduled_start ?? throw new LogicException("booking {$booking->id} has no start"),
            $facts[$booking->id]->confirmed_at === null ? null : CarbonImmutable::parse($facts[$booking->id]->confirmed_at)->utc(),
            (int) $facts[$booking->id]->moves,
        ), $bookings);
    }
}
