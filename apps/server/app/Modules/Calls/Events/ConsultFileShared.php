<?php

declare(strict_types=1);

namespace App\Modules\Calls\Events;

use App\Core\Queues\QueueName;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** `consult.file_shared` on `private-consults.{id}`: a paper was sent beside the call. The id of its line and nothing of the paper. */
final class ConsultFileShared implements ShouldBroadcast
{
    use Dispatchable;

    public string $queue = QueueName::Critical->value;

    public function __construct(public readonly string $consultId, public readonly string $paperId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("consults.{$this->consultId}");
    }

    public function broadcastAs(): string
    {
        return 'consult.file_shared';
    }

    /** @return array{paper: string} */
    public function broadcastWith(): array
    {
        return ['paper' => $this->paperId];
    }
}
