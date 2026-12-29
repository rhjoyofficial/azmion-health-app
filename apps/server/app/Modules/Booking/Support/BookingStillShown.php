<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\MessageAbout;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use Illuminate\Support\Facades\DB;

/**
 * Asked besides the circle of the person: a consult that was hidden from this login meanwhile is not told to it. The doctor of the
 * booking has no right on the person, so for them "hidden" says nothing: they always hear of their own booking. Which doctor that is
 * is asked now, so one who had it before hears no more.
 */
final class BookingStillShown implements MayStillHear
{
    public function __construct(private readonly BookingAccess $access) {}

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        $user = User::query()->find($userId);
        $booking = $about === null ? null : Booking::query()->find($about->id);

        return $user !== null && $booking !== null && (self::isItsDoctor($user, $booking) || ! $this->access->isHiddenFrom($user, $booking));
    }

    private static function isItsDoctor(User $user, Booking $booking): bool
    {
        return $booking->doctor_id !== null && DB::table('doctors')->where('id', $booking->doctor_id)->where('user_id', $user->id)->exists();
    }
}
