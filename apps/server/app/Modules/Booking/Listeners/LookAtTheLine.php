<?php

declare(strict_types=1);

namespace App\Modules\Booking\Listeners;

use App\Modules\Booking\Jobs\TickInstantQueueJob;
use App\Modules\Doctors\Events\DutyStatusChanged;

/** A duty doctor came, went or became free: look at the line now, not in five seconds (plan-WP-12 decisions 38 and 39). */
final class LookAtTheLine
{
    public function handle(DutyStatusChanged $event): void
    {
        TickInstantQueueJob::dispatch();
    }
}
