<?php

declare(strict_types=1);

namespace App\Modules\Booking\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Booking\Actions\Assist\EndAssistSession;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every five minutes: the sessions of health workers whose hour has come (plan-WP-24 decision 22). It only writes the end down; since the
 * hour itself they open nothing, because PersonAccess asks the clock at every request.
 */
final class EndOldAssistSessionsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(EndAssistSession $end): void
    {
        $end->overdue();
    }
}
