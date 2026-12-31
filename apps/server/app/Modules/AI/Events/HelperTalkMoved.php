<?php

declare(strict_types=1);

namespace App\Modules\AI\Events;

use App\Core\Queues\QueueName;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** `ai_chat.moved` on `private-ai-chat-sessions.{id}`: ask the talk again. Not a word of what stands in it. */
final class HelperTalkMoved implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public string $queue = QueueName::Critical->value;

    public function __construct(public readonly string $talkId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("ai-chat-sessions.{$this->talkId}");
    }

    public function broadcastAs(): string
    {
        return 'ai_chat.moved';
    }

    /** @return array{} */
    public function broadcastWith(): array
    {
        return [];
    }
}
