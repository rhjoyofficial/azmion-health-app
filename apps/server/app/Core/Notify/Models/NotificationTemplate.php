<?php

declare(strict_types=1);

namespace App\Core\Notify\Models;

use App\Core\Notify\NotifyChannel;
use App\Core\Notify\TemplateStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use App\Core\Ids\SystemActor;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One version of one message text for one channel and language (spec/02 notification_templates, FR-NTF-03).
 * The database freezes a published version: change wording by publishing a new version and retiring the old one.
 *
 * @property string $id
 * @property string $key
 * @property NotifyChannel $channel
 * @property string $locale
 * @property int $version
 * @property string|null $title
 * @property string $body
 * @property TemplateStatus $status
 * @property string $edited_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class NotificationTemplate extends Model
{
    use HasUuids;

    /** edited_by of the versions shipped by NotificationTemplateSeeder: the system user (WP-03), no person wrote them. */
    public const string SEEDED_BY = SystemActor::ID;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /**
     * The version that is sent now for this key, channel and language, if any.
     *
     * @param  Builder<self>  $query
     */
    public function scopePublishedFor(Builder $query, string $key, NotifyChannel $channel, string $locale): void
    {
        $query->where('key', $key)
            ->where('channel', $channel->value)
            ->where('locale', $locale)
            ->where('status', TemplateStatus::Published->value);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'channel' => NotifyChannel::class,
            'status' => TemplateStatus::class,
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
