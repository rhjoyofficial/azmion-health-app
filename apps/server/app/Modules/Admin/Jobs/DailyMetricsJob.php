<?php

declare(strict_types=1);

namespace App\Modules\Admin\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Admin\Metrics\DailyMetrics;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/** 01:30: the numbers of the last three days that are over, written anew each time, because a consult may be closed late (plan-WP-24 decision 4). */
final class DailyMetricsJob implements ShouldQueue
{
    use Queueable;

    private const int DAYS = 3;

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct()
    {
        // With the other long runs: the default queue hands a job out again after 90 seconds.
        $this->onQueue(QueueName::Reports);
    }

    public function handle(DailyMetrics $metrics, Clock $clock): void
    {
        $failed = null;
        for ($back = self::DAYS; $back >= 1; $back--) {
            try {
                $metrics->store(DhakaTime::date($clock->now()->subDays($back)));
            } catch (RuntimeException $e) {
                $failed = $e;
            }
        }
        if ($failed !== null) {
            throw $failed;
        }
    }
}
