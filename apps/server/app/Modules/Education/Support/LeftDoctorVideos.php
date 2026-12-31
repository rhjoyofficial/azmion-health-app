<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Ids\SystemActor;
use App\Core\Time\Clock;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The published videos of a doctor who has left come off, by nobody's hand (plan-WP-23 decision 27). Nobody could see them any more
 * (ShowableVideo); without this their files would stay for ever.
 */
final class LeftDoctorVideos
{
    public function __construct(private readonly Clock $clock, private readonly AuditLogger $audit) {}

    /** @return Builder<HealthVideo> */
    public static function query(): Builder
    {
        return HealthVideo::query()->where('status', 'published')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('doctors as d')->whereColumn('d.id', 'health_videos.doctor_id')->where('d.status', 'left'));
    }

    public function takeOff(string $videoId): void
    {
        DB::transaction(function () use ($videoId): void {
            $video = self::query()->whereKey($videoId)->lockForUpdate()->first();
            if ($video === null) {
                return;
            }
            $video->update([
                'status' => 'unpublished', 'is_public' => false, 'unpublished_at' => $this->clock->now(), 'unpublished_by' => SystemActor::ID,
                // Read later on pages of both languages.
                'unpublish_reason' => __('videos_common.doctor_left', locale: 'bn').' '.__('videos_common.doctor_left', locale: 'en'),
            ]);
            $this->audit->audit('video.taken_off_left', $video, ['status' => 'published'], ['status' => 'unpublished']);
        }, 2);
    }
}
