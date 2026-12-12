<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Models\Notification;

/**
 * A way out for one notification. DeliverNotification calls it at most once per notification and channel (it holds
 * the row lock and records the outcome); a channel that throws is retried by the queue.
 * Drivers today: InAppChannel, LogChannel. Real push (FCM / APNs) and SMS providers come with their work packages
 * and are bound in ChannelRegistry.
 */
interface Channel
{
    /** $message is the rendered text for this channel; null for in_app, whose text is the row itself. */
    public function deliver(Notification $notification, NotifyChannel $channel, ?RenderedMessage $message): DeliveryOutcome;
}
