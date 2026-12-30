<?php

declare(strict_types=1);

namespace App\Modules\Calls\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Calls\Actions\Room\DecideOverdue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every minute: what follows when time alone has run out (plan-WP-16 decision 17, "Every end" rows 4, 17 and 19). */
final class DecideOverdueJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 25;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Calls);
    }

    public function handle(DecideOverdue $overdue): void
    {
        $overdue->handle();
    }
}
