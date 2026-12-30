<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

use Carbon\CarbonImmutable;

/**
 * Money that has come for a booking and is still looked at: it may buy the booking yet, or go back. Meanwhile nobody is asked to pay for
 * it a second time. The Payments module binds it.
 */
interface HeldMoney
{
    /**
     * @param  array<int, string>  $bookingIds
     * @return array<string, CarbonImmutable> by booking: when it is decided at the latest; one without such money is not in it
     */
    public function until(array $bookingIds): array;
}
