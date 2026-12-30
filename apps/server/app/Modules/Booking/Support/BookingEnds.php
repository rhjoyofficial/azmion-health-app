<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Time\Clock;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Contracts\ConsultEnds;
use Carbon\CarbonImmutable;

/**
 * From when on the money of a booking is earned (plan-WP-13 decision 37). A consult counts from its end, but only once the office has said how the
 * service was (`service_outcome`, WP-16). A patient who did not come: from the start. A cancel: from that moment, for the part that was kept.
 * A doctor who did not come has earned nothing: missing here, whatever the refund rule left.
 */
final readonly class BookingEnds implements ConsultEnds
{
    public function __construct(private Clock $clock) {}

    public function of(array $bookingIds): array
    {
        $rows = Booking::query()->toBase()->leftJoin('consults as c', 'c.booking_id', '=', 'bookings.id')->whereIn('bookings.id', $bookingIds)
            ->selectRaw("bookings.id, CASE bookings.status
                WHEN 'cancelled' THEN bookings.cancelled_at
                WHEN 'no_show_patient' THEN coalesce(bookings.scheduled_start, c.ended_at, c.closed_at)
                WHEN 'no_show_doctor' THEN NULL
                WHEN 'expired' THEN NULL
                ELSE CASE WHEN c.service_outcome IS NOT NULL THEN c.ended_at END
            END AS earned_at")->get();

        $ends = [];
        foreach ($rows as $row) {
            if ($row->earned_at !== null) {
                $ends[(string) $row->id] = CarbonImmutable::parse((string) $row->earned_at)->setTimezone($this->clock->now()->getTimezone());
            }
        }

        return $ends;
    }

    public function doctorAbsent(array $bookingIds): array
    {
        return array_values(Booking::query()->whereKey($bookingIds)->where('status', 'no_show_doctor')->pluck('id')->map(strval(...))->all());
    }
}
