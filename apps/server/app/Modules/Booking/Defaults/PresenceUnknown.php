<?php

declare(strict_types=1);

namespace App\Modules\Booking\Defaults;

use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;

/** Until the calls of WP-16 exist nobody knows who was there, so nobody is ever judged absent. */
final class PresenceUnknown implements CallPresence
{
    public function of(string $bookingId): Presence
    {
        return Presence::Unknown;
    }
}
