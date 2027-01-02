<?php

declare(strict_types=1);

namespace App\Modules\Booking\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Booking\Actions\Queue\RunQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One look at the line of "a doctor now", every 5 seconds, and at once when somebody joins or a doctor becomes free (plan-WP-12
 * decision 38). One at a time. A worker that was killed keeps the line waiting for 15 seconds at most: that is how long the lock lives.
 */
final class TickInstantQueueJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 10;

    public int $uniqueFor = 15;

    public function __construct()
    {
        $this->onQueue(QueueName::Critical);
    }

    public function handle(RunQueue $queue): void
    {
        $queue->handle();
    }
}
