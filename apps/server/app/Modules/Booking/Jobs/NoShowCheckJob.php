<?php

declare(strict_types=1);

namespace App\Modules\Booking\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Booking\Actions\NoShow\CheckNoShows;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Who did not come, asked every minute (plan-WP-12 decision 41). On the queue of the line: a patient whose doctor said yes and closed the
 * laptop waits for this one.
 */
final class NoShowCheckJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Below the time after which the worker is stopped. What is left waits for the next minute: each patient is finished alone. */
    public int $timeout = 50;

    public function __construct()
    {
        $this->onQueue(QueueName::Critical);
    }

    public function handle(CheckNoShows $noShows): void
    {
        $noShows->handle();
    }
}
