<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Jobs;

use App\Modules\Prescriptions\Support\MedicineTimes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every five minutes: the bells of the next quarter of an hour go into the clock of WP-15 (plan-WP-17 decision 37). */
final class PlanMedicineTimesJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    public function handle(MedicineTimes $times): void
    {
        $times->plan();
    }
}
