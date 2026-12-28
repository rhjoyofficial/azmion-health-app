<?php

declare(strict_types=1);

namespace App\Core\Notify\Jobs;

use App\Core\Notify\PlannedReminders;
use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Tells some of the planned reminders that are due. Tried once: what it did not reach is still `pending`, and the next minute finds it. */
final class TellPlannedReminders implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    /** @param  list<string>  $reminderIds  of `scheduled_notifications` */
    public function __construct(public readonly array $reminderIds)
    {
        $this->onQueue(QueueName::Messages);
    }

    public function handle(PlannedReminders $planned): void
    {
        $planned->tell($this->reminderIds);
    }
}
