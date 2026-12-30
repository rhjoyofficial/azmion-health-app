<?php

declare(strict_types=1);

namespace App\Modules\Calls\Enums;

/** `consults.status`. Which step may follow which is held by `consults_guard`. */
enum ConsultStatus: string
{
    case PendingPayment = 'pending_payment';
    case Waiting = 'waiting';
    case InProgress = 'in_progress';
    case Interrupted = 'interrupted';
    case Ended = 'ended';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    /** Somebody may still come into its room. */
    public const array OPEN = ['waiting', 'in_progress', 'interrupted'];

    /** The two have talked, and it is not over. */
    public const array RUNS = ['in_progress', 'interrupted'];
}
