<?php

declare(strict_types=1);

namespace App\Modules\Booking\Enums;

/** Where a patient stands in the line of "a doctor now" (spec/02 queue_entries, plan-WP-12 decisions 34 to 40). */
enum QueueStatus: string
{
    case Waiting = 'waiting';
    case Offered = 'offered';
    case Assigned = 'assigned';
    case Done = 'done';
    case Left = 'left';
    case TimedOut = 'timed_out';

    /** Nobody has said yes yet. */
    public const array IN_LINE = ['waiting', 'offered'];
}
