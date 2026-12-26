<?php

declare(strict_types=1);

namespace App\Modules\Booking\DataRights;

use App\Core\DataRights\PersonRemovalCheck;
use App\Modules\Booking\Support\UpcomingBookings;

/** A child with a consult still to come stays in the family: the parent cancels it, or it takes place, first. */
final class LiveBookingRemoval implements PersonRemovalCheck
{
    public function __construct(private readonly UpcomingBookings $upcoming) {}

    public function liveItems(string $personId): array
    {
        return $this->upcoming->hasAny($personId) ? [LiveBookingBlocker::WORD] : [];
    }
}
