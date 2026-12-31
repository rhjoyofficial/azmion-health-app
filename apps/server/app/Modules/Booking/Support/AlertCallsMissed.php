<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Actions\AfterAlert\EndAlertCall;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use Illuminate\Support\Facades\DB;

/**
 * The calls after a dangerous value that did not take place, for the patient's side (plan-WP-24 decision D24). Such a booking is cancelled in
 * the name of the doctor, and that would read as if the doctor had let the patient down. The history says whether it ended this way: a call
 * that was called off because the patient did not agree is a cancelled one like any other.
 */
final class AlertCallsMissed
{
    /**
     * @param  list<Booking>  $bookings
     * @return array<string, true> by booking id
     */
    public static function among(array $bookings): array
    {
        $ids = [];
        foreach ($bookings as $booking) {
            if ($booking->kind === BookingKind::AlertFollowup->value && $booking->status === BookingStatus::Cancelled->value) {
                $ids[] = $booking->id;
            }
        }

        return $ids === [] ? [] : array_fill_keys(DB::table('booking_status_history')->whereIn('booking_id', $ids)
            ->where('to_status', BookingStatus::Cancelled->value)->where('reason', EndAlertCall::NOT_HELD)->pluck('booking_id')->map(strval(...))->all(), true);
    }
}
