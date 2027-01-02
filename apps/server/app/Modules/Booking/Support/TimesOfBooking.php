<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Doctors\Support\SlotDesk;

/**
 * A booking with an open offer of another doctor has two times: its own, and the one held for the offer (plan-WP-19 decision 16). Whoever
 * changes the booking locks both, with whatever other time they need, by their ids and before the booking.
 */
final class TimesOfBooking
{
    public function __construct(private readonly Interventions $interventions, private readonly SlotDesk $slots) {}

    /**
     * @param  list<string|null>  $slotIds  the time of the booking and any other
     * @return string|null the time of the open offer
     */
    public function lock(string $bookingId, array $slotIds): ?string
    {
        $offered = $this->interventions->pendingOf($bookingId)?->newSlotId;
        $ids = array_values(array_unique(array_filter([...$slotIds, $offered])));
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            $this->slots->lock($id);
        }

        return $offered;
    }
}
