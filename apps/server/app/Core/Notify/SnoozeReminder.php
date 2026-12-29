<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Models\ScheduledNotification;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Remind me again" (plan-WP-15 decision 15): a new row after `reminders.snooze_minutes`, one count higher; the old one says
 * `snoozed`. Pressed twice it is the same new row. The button comes with WP-17.
 */
final class SnoozeReminder
{
    /** The database holds the same number. */
    public const int MOST = 10;

    public function __construct(private readonly Clock $clock, private readonly SettingsService $settings) {}

    /** @return ScheduledNotification|null the row that comes next; null: not theirs, not told yet, done already, or put off often enough */
    public function handle(User $user, string $reminderId): ?ScheduledNotification
    {
        if (! Str::isUuid($reminderId)) {
            return null;
        }

        return DB::transaction(function () use ($user, $reminderId): ?ScheduledNotification {
            $row = ScheduledNotification::query()->whereKey($reminderId)->where('user_id', $user->id)->lockForUpdate()->first();
            if ($row?->status === 'snoozed') {
                return $row->snoozedTo()->first();
            }
            if ($row === null || $row->status !== 'sent' || $row->snooze_count >= self::MOST) {
                return null;
            }
            $now = $this->clock->now();
            $row->update(['status' => 'snoozed', 'updated_at' => $now]);

            return ScheduledNotification::query()->create([
                'user_id' => $row->user_id, 'person_id' => $row->person_id, 'template_key' => $row->template_key,
                'ref_type' => $row->ref_type, 'ref_id' => $row->ref_id, 'fire_at' => $now->addMinutes($this->settings->int('reminders.snooze_minutes')),
                'status' => 'pending', 'snooze_count' => $row->snooze_count + 1, 'snoozed_from_id' => $row->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }, 3);
    }
}
