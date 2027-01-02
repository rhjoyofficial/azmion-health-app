<?php

declare(strict_types=1);

namespace App\Modules\Booking\DataRights;

use App\Core\DataRights\TellsItsDay;
use App\Modules\Booking\Support\UpcomingBookings;
use Carbon\CarbonImmutable;

/**
 * Nobody is deleted while a doctor waits for them or a time is held for them: the booking is cancelled or over first. It is
 * asked under the lock on the person that every booking takes too, so of a booking and an accept one always sees the other.
 */
final class LiveBookingBlocker implements TellsItsDay
{
    public const string WORD = 'live_booking';

    public function __construct(private readonly UpcomingBookings $upcoming) {}

    public function blocks(string $personId): ?string
    {
        return $this->upcoming->hasAny($personId) ? self::WORD : null;
    }

    public function day(string $personId): ?CarbonImmutable
    {
        return $this->upcoming->firstStart($personId);
    }
}
