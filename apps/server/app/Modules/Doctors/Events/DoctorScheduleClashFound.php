<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use InvalidArgumentException;

/**
 * Times patients hold can no longer be kept (decision 35). It is a hint and may be lost in a crash: the durable list is
 * the query on future held and booked slots whose `release_to` is not `open`.
 */
final readonly class DoctorScheduleClashFound implements ShouldDispatchAfterCommit
{
    /** Why the doctor cannot attend. */
    public const array CAUSES = ['plan_edit', 'leave', 'blocked', 'suspended', 'hidden', 'expired', 'left'];

    /** @param  list<string>  $slotIds */
    public function __construct(
        public string $doctorId,
        public string $cause,
        public array $slotIds,
    ) {
        if (! in_array($cause, self::CAUSES, true)) {
            throw new InvalidArgumentException("not a cause of a schedule clash: {$cause}");
        }
    }
}
