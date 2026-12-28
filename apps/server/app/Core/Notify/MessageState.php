<?php

declare(strict_types=1);

namespace App\Core\Notify;

/** Where a message stands (`message_logs.status`, plan-WP-15 decision 2). The database holds which way it may move. */
enum MessageState: string
{
    case Queued = 'queued';

    /** Goes at `due_at`: another try, "later" from the service, quiet hours, our own brake. */
    case Waiting = 'waiting';

    /** A worker has taken it and asks the service. */
    case Sending = 'sending';

    /** Written down instead of sent: only on a developer PC and in tests. */
    case Logged = 'logged';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Failed = 'failed';

    /** We asked and got no answer: nobody can say whether it went out. */
    case Unknown = 'unknown';

    /** We did not send it; `reason` says why. */
    case Skipped = 'skipped';

    /** Only this lets a step go on that needs the person to have been told (decision 1): never `unknown`, never `waiting`. */
    public function handedOver(): bool
    {
        return in_array($this, [self::Sent, self::Delivered, self::Logged], true);
    }

    public function isOpen(): bool
    {
        return in_array($this, [self::Queued, self::Waiting, self::Sending], true);
    }
}
