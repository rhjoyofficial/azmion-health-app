<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use Illuminate\Support\Facades\DB;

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

    /**
     * The same for a last day that came nearer: only the times after it. Nothing is told again when the end did not move or
     * moved away.
     *
     * @param  string|null  $before  `credentials_valid_until` as it was
     * @param  array{was: bool, is: bool, slots: SlotChanges}  $changes
     */
    public static function tellAfterEnd(string $doctorId, ?string $before, array $changes): void
    {
        /** @var string|null $until */
        $until = DB::table('doctors')->where('id', $doctorId)->value('credentials_valid_until');
        if ($before === null || ($until !== null && $until >= $before)) {
            return;
        }
        $end = $until === null ? null : DhakaTime::dayEnd($until);
        $changes['slots']['kept'] = array_values(array_filter($changes['slots']['kept'], fn (array $slot): bool => $end === null || $slot['starts_at'] >= $end));
        self::tell($doctorId, 'expired', $changes);
    }
}
