<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * An empty shell (plan-WP-15, "Files that change"): SendMessage has taken its place. It stays for one release, so that the jobs of
 * the version before, which still stand on the queue when this one starts, end well. Nobody dispatches it. Take it away with WP-16.
 */
final class DeliverNotification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $notificationId,
        public readonly string $createdAt,
        public readonly NotifyChannel $channel,
        public readonly ?RenderedMessage $message = null,
    ) {
        $this->onQueue(QueueName::Default);
    }

    public function handle(): void {}
}
