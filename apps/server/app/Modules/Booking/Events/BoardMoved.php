<?php

declare(strict_types=1);

namespace App\Modules\Booking\Events;

use App\Core\Queues\QueueName;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Something changed on the board of this shift (plan-WP-19 decision 20): its id and two counts. A channel asks for the right only when
 * somebody joins, so nothing in here needs one: whoever left the shift learns a number, and the page is refused at its next question.
 */
final class BoardMoved implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public string $queue = QueueName::Critical->value;

    public function __construct(private readonly string $shiftId, private readonly int $waiting, private readonly int $doctors) {}

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel('duty-shifts.'.$this->shiftId);
    }

    public function broadcastAs(): string
    {
        return 'board.moved';
    }

    /** @return array{id: string, waiting: int, doctors: int} */
    public function broadcastWith(): array
    {
        return ['id' => $this->shiftId, 'waiting' => $this->waiting, 'doctors' => $this->doctors];
    }
}
