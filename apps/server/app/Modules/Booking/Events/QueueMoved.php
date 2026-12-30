<?php

declare(strict_types=1);

namespace App\Modules\Booking\Events;

use App\Core\Queues\QueueName;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Something changed for this patient in the line of "a doctor now" (plan-WP-12 decision 44). It says only that: the page asks the
 * server, and the server asks for the access again.
 */
final class QueueMoved implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public string $queue = QueueName::Critical->value;

    public function __construct(private readonly string $bookingId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('bookings.'.$this->bookingId);
    }

    public function broadcastAs(): string
    {
        return 'queue.moved';
    }

    /** @return array{id: string} */
    public function broadcastWith(): array
    {
        return ['id' => $this->bookingId];
    }
}
