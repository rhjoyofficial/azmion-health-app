<?php

declare(strict_types=1);

namespace Database\Factories\Core;

use App\Core\Notify\Models\ScheduledNotification;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a pending medicine reminder for a fresh login, due in one hour, never snoozed. ref_id names no real row
 * (polymorphic column, no FK).
 *
 * @extends Factory<ScheduledNotification>
 */
final class ScheduledNotificationFactory extends Factory
{
    protected $model = ScheduledNotification::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'template_key' => 'reminder.medicine',
            'ref_type' => 'medication_reminder',
            'ref_id' => (string) Str::uuid7(),
            'fire_at' => CarbonImmutable::now()->addHour(),
            'status' => 'pending',
            'snooze_count' => 0,
            'snoozed_from_id' => null,
            'notification_id' => null,
        ];
    }

    /** The follow-up row a snooze of $from creates, for the same user and thing, one count higher. */
    public function snoozeOf(ScheduledNotification $from): static
    {
        return $this->state(fn (array $attributes) => [
            'user_id' => $from->user_id,
            'template_key' => $from->template_key,
            'ref_type' => $from->ref_type,
            'ref_id' => $from->ref_id,
            'fire_at' => $from->fire_at->addMinutes(10),
            'snooze_count' => $from->snooze_count + 1,
            'snoozed_from_id' => $from->id,
        ]);
    }
}
