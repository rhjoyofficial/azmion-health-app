<?php

declare(strict_types=1);

namespace App\Modules\Payments\Listeners;

use App\Modules\Doctors\Events\DoctorPhoneChanged;
use App\Modules\Payments\Actions\Payouts\StopPayouts;

/** Number and second step of a doctor login were both changed: whoever holds that phone now does not get the money before two people looked. */
final readonly class StopPayoutsAfterRecovery
{
    public function __construct(private StopPayouts $stop) {}

    public function handle(DoctorPhoneChanged $event): void
    {
        if ($event->withSecondStepReset) {
            $this->stop->afterRecovery($event->doctorId);
        }
    }
}
