<?php

declare(strict_types=1);

namespace App\Core\Notify\Contracts;

/**
 * Reminders that nobody plans ahead: their owner reads each minute from its own rows what is due now (plan-WP-15 decision 12). Bound
 * by its module under the tag; `reminders:run` asks each of them every minute.
 */
interface ReminderRound
{
    public const string TAG = 'notify.reminder_rounds';

    /** Hands the work of this minute to the queue. A minute that never ran is made good by the next ones, and nothing is told twice. */
    public function handOut(): void;
}
