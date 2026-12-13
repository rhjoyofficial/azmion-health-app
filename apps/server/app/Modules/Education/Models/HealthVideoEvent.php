<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Education\HealthVideoEventFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One play or completed view of a health video (spec/02 health_video_events, FR-EDU-01). No clinical data. APPEND-ONLY
 * (UPDATE, DELETE, TRUNCATE refused) and PARTITIONED monthly on occurred_at: the table key is (id, occurred_at), id
 * alone is unique; old months leave by detaching a partition. No foreign keys (plan-WP-05 decision 4): video_id and
 * user_id are plain uuid attributes. Daily totals go to daily_metrics and health_videos.play_count.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property CarbonImmutable $occurred_at
 * @property string $video_id
 * @property string|null $user_id
 * @property string $event
 * @property bool $low_data
 * @property string $surface
 * @property CarbonImmutable $created_at
 */
#[UseFactory(HealthVideoEventFactory::class)]
final class HealthVideoEvent extends Model
{
    /** @use HasFactory<HealthVideoEventFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'health_video_events';

    protected $guarded = [];

    // Append-only: no updated_at column.
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'low_data' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }
}
