<?php

declare(strict_types=1);

namespace App\Modules\Calls\Events;

use App\Core\Queues\QueueName;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** `consult.message_created` on `private-consults.{id}`: a new line stands beside the call. The id of the line and nothing of it. */
final class ConsultMessageCreated implements ShouldBroadcast
{
    use Dispatchable;

    public string $queue = QueueName::Critical->value;

    public function __construct(public readonly string $consultId, public readonly string $messageId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("consults.{$this->consultId}");
    }

    public function broadcastAs(): string
    {
        return 'consult.message_created';
    }

    /** @return array{message: string} */
    public function broadcastWith(): array
    {
        return ['message' => $this->messageId];
    }
}
