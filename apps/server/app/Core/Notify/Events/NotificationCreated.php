<?php

declare(strict_types=1);

namespace App\Core\Notify\Events;

use App\Core\Queues\QueueName;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * The live line of the notice centre (plan-WP-15 decision 16): a page of this login that is open hears that there is something new and
 * asks for it. Only the id, what it is about and the key go out, never a title or a text: whoever may read them is asked on the way in.
 */
final class NotificationCreated implements ShouldBroadcast
{
    public string $queue = QueueName::Default->value;

    public function __construct(
        private readonly string $userId,
        private readonly string $id,
        private readonly ?string $type,
        private readonly string $templateKey,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('users.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    /** @return array{id: string, type: string|null, title_key: string} */
    public function broadcastWith(): array
    {
        return ['id' => $this->id, 'type' => $this->type, 'title_key' => $this->templateKey];
    }
}
