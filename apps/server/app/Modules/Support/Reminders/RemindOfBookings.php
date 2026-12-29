<?php

declare(strict_types=1);

namespace App\Modules\Support\Reminders;

use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Tells the reminders of some bookings for one mark. Tried once: what it did not tell is found again by the next minute. */
final class RemindOfBookings implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    /** @param  list<string>  $bookingIds */
    public function __construct(public readonly int $mark, public readonly array $bookingIds)
    {
        $this->onQueue(QueueName::Messages);
    }

    public function handle(BookingReminders $reminders): void
    {
        $reminders->tell($this->mark, $this->bookingIds);
    }
}
