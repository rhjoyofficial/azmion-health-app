<?php

declare(strict_types=1);

namespace App\Core\Notify;

/** What a channel did with one message. Both end the delivery: a skipped channel is not tried again. */
enum DeliveryOutcome: string
{
    case Sent = 'sent';
    // Nothing to send to, for example no email address or no device token.
    case Skipped = 'skipped';
}
