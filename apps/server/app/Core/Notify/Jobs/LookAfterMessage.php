<?php

declare(strict_types=1);

namespace App\Core\Notify\Jobs;

use App\Core\Notify\MessageDelivery;
use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * What became of a message that was taken and never answered (plan-WP-15 decision 2). For a ring, a dangerous value and the night
 * alarm it is told the moment the message is taken, 45 seconds ahead; for all others `messages:run` starts it after 2 minutes.
 */
final class LookAfterMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** It may ask the service and then send once more. */
    public int $timeout = 50;

    public function __construct(public readonly string $id)
    {
        $this->onQueue(QueueName::Critical);
    }

    public function handle(MessageDelivery $delivery): void
    {
        $delivery->lookAfter($this->id);
    }
}
