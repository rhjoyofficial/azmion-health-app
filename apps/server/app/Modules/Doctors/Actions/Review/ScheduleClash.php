<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;

/**
 * Says after the commit which held and booked times a change of the review left without a doctor (plan-WP-11 decisions 23
 * and 35). It is a hint for the booking work packages; the durable list is the query on the slots themselves.
 *
 * @phpstan-import-type SlotChanges from ReconcileSlots
 */
final class ScheduleClash
{
    /** @param  array{was: bool, is: bool, slots: SlotChanges}  $changes  the answer of RecomputeBookability */
    public static function tell(string $doctorId, string $cause, array $changes): void
    {
        $slotIds = array_column($changes['slots']['kept'], 'id');
        if ($slotIds !== []) {
            event(new DoctorScheduleClashFound($doctorId, $cause, $slotIds));
        }
    }
}
