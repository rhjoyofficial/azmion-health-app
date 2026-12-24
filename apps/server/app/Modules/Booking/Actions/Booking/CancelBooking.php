<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CancelBy;
use LogicException;

/**
 * Ends a booking before its start: slot, booking, consult, in this order (plan-WP-12 decisions 29 and 30).
 *
 * NOT BUILT YET: the lead fixed the signature, so that group D writes against it; group B fills it in.
 */
final class CancelBooking
{
    /**
     * @param  string  $bookingId  the caller has asked who may
     * @return Booking as it is now: cancelled. It refuses with a BookingProblem: share_changed, too_late_to_cancel,
     *                 not_open_any_more, stale_write (409)
     */
    public function handle(string $bookingId, CancelBy $by): Booking
    {
        throw new LogicException("group B of WP-12a builds the cancel of {$bookingId} ({$by->reason->value})");
    }
}
