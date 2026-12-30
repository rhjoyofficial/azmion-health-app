<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Settings\SettingsService;
use App\Models\User;

/**
 * How many unpaid bookings one login may hold, and how many it may let run out in a day (plan-WP-12 decision 17). Asked under the lock of
 * the login (StillSignedIn), so the count holds to the commit; a time and a place in the instant line count together.
 */
final class UnpaidLimit
{
    /** What assert() reads, for SettingsService::readAhead(). */
    public const array SETTINGS = ['booking.max_unpaid', 'booking.max_lapsed_per_day'];

    public function __construct(private readonly UpcomingBookings $upcoming, private readonly SettingsService $settings) {}

    /** @throws BookingProblem too_many_unpaid (409) */
    public function assert(User $booker): void
    {
        $most = $this->settings->int('booking.max_unpaid');
        if ($this->upcoming->unpaidOf($booker->id) >= $most) {
            throw new BookingProblem('too_many_unpaid', field: 'unpaid', facts: ['reason' => 'unpaid', 'limit' => $most]);
        }
        $most = $this->settings->int('booking.max_lapsed_per_day');
        $again = $this->upcoming->mayHoldAgainAt($booker->id, $most);
        if ($again !== null) {
            throw BookingProblem::tooManyLetGo($most, $again, (string) $this->settings->get('brand.support_phone'));
        }
    }
}
