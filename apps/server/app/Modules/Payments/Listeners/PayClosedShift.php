<?php

declare(strict_types=1);

namespace App\Modules\Payments\Listeners;

use App\Modules\Doctors\Events\ShiftClosed;
use App\Modules\Payments\Jobs\PayShiftJob;

/** The hours of a shift become money as soon as it is closed (plan-WP-13 decision 51). */
final class PayClosedShift
{
    public function handle(ShiftClosed $event): void
    {
        PayShiftJob::dispatch($event->shiftId);
    }
}
