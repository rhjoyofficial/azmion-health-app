<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Jobs;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\DoctorPortal\Support\DayNumbers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** 01:30: the numbers of the doctors for the last three days that are over, written anew each time, because a consult may be closed late (plan-WP-19 decision 25). */
final class DailyStatsJob implements ShouldQueue
{
    use Queueable;

    private const int DAYS = 3;

    public function handle(DayNumbers $numbers, Clock $clock): void
    {
        for ($back = self::DAYS; $back >= 1; $back--) {
            $numbers->store(DhakaTime::date($clock->now()->subDays($back)));
        }
    }
}
