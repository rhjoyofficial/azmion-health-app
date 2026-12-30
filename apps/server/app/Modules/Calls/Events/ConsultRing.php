<?php

declare(strict_types=1);

namespace App\Modules\Calls\Events;

use App\Core\Queues\QueueName;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** `consult.ring` on `private-consults.{id}`: the bell on every open page of this consult. The id of the ring and nothing else. */
final class ConsultRing implements ShouldBroadcast
{
    use Dispatchable;

    public string $queue = QueueName::Critical->value;

    public function __construct(public readonly string $consultId, public readonly string $ringId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("consults.{$this->consultId}");
    }

    public function broadcastAs(): string
    {
        return 'consult.ring';
    }

    /** @return array{ring: string} */
    public function broadcastWith(): array
    {
        return ['ring' => $this->ringId];
    }
}
