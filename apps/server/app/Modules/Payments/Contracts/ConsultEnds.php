<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

/** When a booking was earned (plan-WP-13 decision 37). The Booking module binds it; it knows how its bookings end. */
interface ConsultEnds
{
    /**
     * The moment from which the days of waiting count: the end of a consult whose outcome the office has settled, the start of one the patient
     * did not come to, the cancel. A booking that is missing in the answer is not earned yet, however long ago it was.
     *
     * @param  list<string>  $bookingIds
     * @return array<string, CarbonImmutable> by booking
     */
    public function of(array $bookingIds): array;

    /**
     * Those to which the doctor did not come. Whatever the refund rule left of such a booking was earned by nobody.
     *
     * @param  list<string>  $bookingIds
     * @return list<string>
     */
    public function doctorAbsent(array $bookingIds): array;
}
