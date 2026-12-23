<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Daily at 06:00 Dhaka (plan-WP-08 decision 38): offers a dependant who reached the age an own account.
 * On the schedule since F0; it does nothing at all until part F3 fills it.
 */
final class OwnAccountAgeJob implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(): void {}
}
