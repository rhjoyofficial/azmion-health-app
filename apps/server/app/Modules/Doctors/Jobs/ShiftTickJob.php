<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Modules\Doctors\Actions\Roster\TickShifts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every minute (plan-WP-11 decision 40). The next minute does what this one could not, so it is never tried again. */
final class ShiftTickJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(TickShifts $tick): void
    {
        $tick->handle();
    }
}
