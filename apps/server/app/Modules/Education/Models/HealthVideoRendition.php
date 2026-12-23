<?php

declare(strict_types=1);

namespace App\Modules\Education\Models;

use App\Core\Database\ModuleRecord;
use Carbon\CarbonImmutable;
use Database\Factories\Education\HealthVideoRenditionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stream of a health video, standard or low_data: one MP4 file (H.264 in yuv420p, a key frame every 2 seconds at
 * most, AAC-LC or no sound, the index in front), not the HLS playlist of spec/02 (plan-WP-10 decision 24a; FR-EDU-01, 06). One per kind per video. A rendition never changes video or kind; while its video is published it
 * cannot be deleted, cannot leave `ready` and keeps its file (plan-WP-05 R24). Removed with its video (CASCADE).
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $video_id
 * @property string $kind
 * @property string|null $file_id
 * @property int $height
 * @property int $bitrate_kbps
 * @property string $status
 * @property string|null $error
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(HealthVideoRenditionFactory::class)]
final class HealthVideoRendition extends Model
{
    /** @use HasFactory<HealthVideoRenditionFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'health_video_renditions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'height' => 'integer',
            'bitrate_kbps' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<HealthVideo, $this> */
    public function video(): BelongsTo
    {
        return $this->belongsTo(HealthVideo::class, 'video_id');
    }
}
