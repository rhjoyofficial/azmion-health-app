<?php

declare(strict_types=1);

namespace App\Core\Notify\Contracts;

use App\Core\Notify\NotificationLink;

/**
 * Whoever plans reminders in `scheduled_notifications` answers for them when they are due (plan-WP-15 decision 15), bound per
 * `ref_type` in ReminderSources. Asked with ids only, in the minute the reminder fires.
 */
interface ReminderSource
{
    /** Is it still to be told: the thing stands, nobody has done it meanwhile, and this login may still hear of it? */
    public function stillWanted(string $refId, string $userId): bool;

    /** @return array<string, string|int> the values of its text, as they are now */
    public function values(string $refId, string $userId): array;

    /** Where the notice leads. */
    public function link(string $refId, string $userId): ?NotificationLink;
}
