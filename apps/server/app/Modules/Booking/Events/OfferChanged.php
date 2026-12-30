<?php

declare(strict_types=1);

namespace App\Modules\Booking\Events;

use App\Core\Queues\QueueName;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** An offer came to this duty doctor, or is gone (plan-WP-12 decision 44): the id of the entry and nothing of the patient. */
final class OfferChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    public string $queue = QueueName::Critical->value;

    public function __construct(private readonly string $doctorId, private readonly string $entryId, private readonly bool $isOpen) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('doctors.'.$this->doctorId);
    }

    public function broadcastAs(): string
    {
        return 'offer.changed';
    }

    /** @return array{id: string, open: bool} */
    public function broadcastWith(): array
    {
        return ['id' => $this->entryId, 'open' => $this->isOpen];
    }
}
