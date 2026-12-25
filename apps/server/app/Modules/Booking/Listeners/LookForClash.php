<?php

declare(strict_types=1);

namespace App\Modules\Booking\Listeners;

use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;

/** A doctor lost times that patients hold: look at them now, not in five minutes (plan-WP-12 decision 31). The job asks for the cause. */
final class LookForClash
{
    public function handle(DoctorScheduleClashFound $event): void
    {
        if ($event->slotIds !== []) {
            TellPatientsDoctorIsOutJob::dispatch($event->slotIds);
        }
    }
}
