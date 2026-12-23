<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every hour from 10:00 to 17:00 Dhaka (plan-WP-08 decision 51): queues the last notices and the erasures that are due.
 * On the schedule since F0; it does nothing at all until part F2 fills it.
 */
final class RunDueDeletionsJob implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(): void {}
}
