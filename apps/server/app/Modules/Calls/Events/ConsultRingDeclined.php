<?php

declare(strict_types=1);

namespace App\Modules\Calls\Events;

use App\Core\Queues\QueueName;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** `consult.ring_declined` on `private-consults.{id}`: the patient's side said "not now". */
final class ConsultRingDeclined implements ShouldBroadcast
{
    use Dispatchable;

    public string $queue = QueueName::Critical->value;

    public function __construct(public readonly string $consultId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("consults.{$this->consultId}");
    }

    public function broadcastAs(): string
    {
        return 'consult.ring_declined';
    }

    /** @return array<string, never> */
    public function broadcastWith(): array
    {
        return [];
    }
}
