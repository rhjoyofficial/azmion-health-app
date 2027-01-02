<?php

declare(strict_types=1);

namespace App\Modules\Booking\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Booking\Actions\Referrals\ExpireReferrals;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Ends the referrals whose days are over, every hour (plan-WP-12 decision 43). */
final class ExpireReferralsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(ExpireReferrals $referrals): void
    {
        $referrals->handle();
    }
}
