<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\DoctorPortal\Support\EmergencyNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every morning, for as long as one waits: the emergency accesses that nobody has looked at in time (plan-WP-19 decision 23). */
final class LateEmergencyReviewsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Default);
    }

    public function handle(EmergencyNotices $notices): void
    {
        $notices->late();
    }
}
