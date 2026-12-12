<?php

declare(strict_types=1);

namespace App\Core\Notify\Channels;

use App\Core\Notify\Channel;
use App\Core\Notify\DeliveryOutcome;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\RenderedMessage;

/**
 * The notification centre (FR-NTF-02): the row is the message, so there is nothing to send. The job records in_app
 * as delivered. The Notifications module (M09) adds the `notification.created` Reverb event here (spec/05).
 */
final class InAppChannel implements Channel
{
    public function deliver(Notification $notification, NotifyChannel $channel, ?RenderedMessage $message): DeliveryOutcome
    {
        return DeliveryOutcome::Sent;
    }
}
