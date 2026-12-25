<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Office;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Http\Support\OfficeRows;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CallList;
use App\Modules\Booking\Support\OfficeSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The office list of AD-15 (plan-WP-12 decisions 31 and 46), soonest first, by cursor. With no day it is today; the call list and a
 * search look at every day. A booking without a start (WP-12b, the doctor now) is not in it.
 */
final class ListOfficeBookings
{
    public function __construct(
        private readonly OfficeSearch $search,
        private readonly CallList $calls,
        private readonly OfficeRows $rows,
        private readonly Clock $clock,
    ) {}

    /**
     * @return Paginated<array<string, mixed>> of OfficeBookingRow
     *
     * @throws InvalidListQuery 422
     */
    public function handle(User $viewer, Request $request): Paginated
    {
        $bookings = Booking::query()->whereNotNull('scheduled_start');
        $sent = $request->headers->get(OfficeSearch::HEADER);
        $found = $sent === null ? [] : $this->search->find($sent);
        $filters = (array) $request->query('filter');
        if ($sent !== null) {
            $bookings->whereIn('id', array_keys($found));
        } elseif (! isset($filters['day']) && ! isset($filters['doctor_out'])) {
            self::onDay($bookings, DhakaTime::date($this->clock->now()));
        }
        $page = ListQuery::from($request)->filters([
            'day' => fn (Builder $query, string $day) => self::onDay($query, self::day($day)),
            'status' => fn (Builder $query, string $status) => $query->where('status', BookingStatus::tryFrom($status)->value ?? throw InvalidListQuery::filter('status', 'Not a state of a booking.')),
            'kind' => fn (Builder $query, string $kind) => $query->where('kind', BookingKind::tryFrom($kind)->value ?? throw InvalidListQuery::filter('kind', 'Not a type of a booking.')),
            'doctor_out' => fn (Builder $query, string $on) => $on === '1' ? $this->calls->narrow($query) : throw InvalidListQuery::filter('doctor_out', 'Only 1.'),
        ])->defaultSort('scheduled_start')->cursor($bookings);

        // The rows and the lines of the access log together: no number leaves without its line.
        return new Paginated(DB::transaction(fn (): array => $this->rows->ofList($viewer, $page->data, $found)), $page->meta, $page->links);
    }

    private static function day(string $day): string
    {
        $parsed = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $part) === 1 && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);

        return $parsed ? $day : throw InvalidListQuery::filter('day', 'A day is YYYY-MM-DD.');
    }

    /** @param  Builder<covariant Model>  $bookings */
    private static function onDay(Builder $bookings, string $day): void
    {
        $bookings->where('scheduled_start', '>=', DhakaTime::dayStart($day))->where('scheduled_start', '<', DhakaTime::dayEnd($day));
    }
}
