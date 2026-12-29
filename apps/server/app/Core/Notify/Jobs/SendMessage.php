<?php

declare(strict_types=1);

namespace App\Core\Notify\Jobs;

use App\Core\Notify\MessageDelivery;
use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one message of `message_logs` (plan-WP-15 decision 2). Started by the Outbox after the commit, and again by `messages:run`
 * when it was lost. Tried once: everything it did stands in the row, and that decides whether and when there is a next try.
 */
final class SendMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** The service gets 5 seconds to connect and 15 in all; the queue hands the job to nobody else for 90. */
    public int $timeout = 40;

    public function __construct(public readonly string $id)
    {
        $this->onQueue(QueueName::Messages);
    }

    public function handle(MessageDelivery $delivery): void
    {
        $delivery->run($this->id);
    }
}
