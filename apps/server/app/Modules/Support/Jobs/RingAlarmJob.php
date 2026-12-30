<?php

declare(strict_types=1);

namespace App\Modules\Support\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Support\Support\StaffAlarm;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** After a danger word: wakes our people if the brake allows it (plan-WP-15 decision 34). It names nobody. */
final class RingAlarmJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct()
    {
        $this->onQueue(QueueName::Critical);
    }

    public function handle(StaffAlarm $alarm): void
    {
        $alarm->ring();
    }
}
