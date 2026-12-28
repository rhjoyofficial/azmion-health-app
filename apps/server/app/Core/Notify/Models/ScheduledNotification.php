<?php

declare(strict_types=1);

namespace App\Core\Notify\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Core\ScheduledNotificationFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A reminder due at a set moment (spec/02 scheduled_notifications, FR-BKG-06, FR-RX-10, lead decision G7 snooze).
 * The dispatch job turns a pending row into a notification at fire_at. A snooze creates a new row pointing back at
 * the snoozed one (at most one snooze per row, at most 10 in a chain). ref_type + ref_id name the thing the reminder
 * is about (polymorphic, no FK); notification_id names the notification it became (no FK: notifications is
 * partitioned); person_id names the person the reminder is about. Plain model: the Notify tool owns the rules.
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $person_id
 * @property string $template_key
 * @property string $ref_type
 * @property string $ref_id
 * @property CarbonImmutable $fire_at
 * @property string $status
 * @property int $snooze_count
 * @property string|null $snoozed_from_id
 * @property string|null $notification_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(ScheduledNotificationFactory::class)]
final class ScheduledNotification extends Model
{
    /** @use HasFactory<ScheduledNotificationFactory> */
    use HasFactory, HasUuids;

    protected $table = 'scheduled_notifications';

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'fire_at' => 'immutable_datetime',
            'snooze_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<ScheduledNotification, $this> */
    public function snoozedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'snoozed_from_id');
    }

    /** @return HasOne<ScheduledNotification, $this> */
    public function snoozedTo(): HasOne
    {
        return $this->hasOne(self::class, 'snoozed_from_id');
    }
}
