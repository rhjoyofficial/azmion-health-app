<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\MessageAbout;
use App\Models\User;
use App\Modules\Booking\Models\Booking;

/** Asked besides the circle of the person: a consult that was hidden from this login meanwhile is not told to it. */
final class BookingStillShown implements MayStillHear
{
    public function __construct(private readonly BookingAccess $access) {}

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        $user = User::query()->find($userId);
        $booking = $about === null ? null : Booking::query()->find($about->id);

        return $user !== null && $booking !== null && ! $this->access->isHiddenFrom($user, $booking);
    }
}
