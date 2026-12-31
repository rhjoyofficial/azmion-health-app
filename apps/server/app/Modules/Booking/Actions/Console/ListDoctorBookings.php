<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Console;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Http\Support\DoctorBookingRows;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** One Dhaka day of the doctor's own bookings, soonest first, in the states of plan-WP-12 decision 6 only. */
final class ListDoctorBookings
{
    public function __construct(
        private readonly DoctorBookingRows $rows,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @return array{day: string, isApproved: bool, officePhone: string|null, bookings: Paginated<array<string, mixed>>} ConsoleBookingsPage
     *
     * @throws InvalidListQuery 422
     */
    public function handle(User $doctor, Request $request): array
    {
        $day = $this->day($request->query('day'));
        $page = ListQuery::from($request)->defaultSort('scheduled_start')->cursor($this->on($doctor, $day));

        $isApproved = ApprovedDoctor::idOf($doctor) !== null;

        return [
            'day' => $day,
            'isApproved' => $isApproved,
            // The page tells a doctor who sees nobody to call the office.
            'officePhone' => $isApproved ? null : (string) $this->settings->get('brand.support_phone'),
            'bookings' => new Paginated($this->rows->of($page->data), $page->meta, $page->links),
        ];
    }

    /**
     * The beginning of a day for the home page of the console (plan-WP-19 decision 1).
     *
     * @return array{rows: array<string, array<string, mixed>>, hasMore: bool} ConsoleBookingRow by booking
     */
    public function ofDay(User $doctor, string $day, int $most): array
    {
        $found = $this->on($doctor, $day)->orderBy('scheduled_start')->orderBy('id')->limit($most + 1)->get()->all();
        $shown = array_slice(array_values($found), 0, $most);

        return ['rows' => array_combine(array_column($shown, 'id'), $this->rows->of($shown)), 'hasMore' => count($found) > $most];
    }

    /** @return Builder<Booking> */
    private function on(User $doctor, string $day): Builder
    {
        return $this->readable(Booking::query()->whereIn('doctor_id', ApprovedDoctor::ids($doctor))
            ->where('scheduled_start', '>=', DhakaTime::dayStart($day))->where('scheduled_start', '<', DhakaTime::dayEnd($day)));
    }

    /**
     * BookingAccess::doctorMayRead() as a question about many rows; DoctorBookingsTest holds the two together in every state.
     *
     * @param  Builder<Booking>  $bookings
     * @return Builder<Booking>
     */
    private function readable(Builder $bookings): Builder
    {
        $since = $this->clock->now()->subDays($this->settings->int('access.consult_window_days'))->format('Y-m-d H:i:s.uP');

        return $bookings->where(fn (Builder $either) => $either
            ->where('status', BookingStatus::InCall->value)
            ->orWhere(fn (Builder $open) => $open->whereIn('status', [BookingStatus::Confirmed->value, BookingStatus::Assigned->value])
                ->where('scheduled_start', '>=', $since))
            ->orWhere(fn (Builder $done) => $done->where('status', BookingStatus::Completed->value)
                ->whereRaw('coalesce((SELECT c.closed_at FROM consults c WHERE c.booking_id = bookings.id), bookings.scheduled_start) >= ?::timestamptz', [$since])));
    }

    /** The day of the address, else today: a page of a day is opened by hand and by an old bookmark. */
    private function day(mixed $asked): string
    {
        $isDay = is_string($asked) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $asked, $part) === 1 && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);

        return $isDay ? $asked : DhakaTime::date($this->clock->now());
    }
}
