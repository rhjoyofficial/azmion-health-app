<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Staff;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Staff put a published video on the public website, or take it off there (plan-WP-23 decision 24). Whoever may change the website may do
 * it, also with a doctor's video: that somebody approved it is decided already. The database refuses what lacks() names as well.
 */
final class SwitchWebsite
{
    public function __construct(private readonly VideoRows $rows, private readonly AuditLogger $audit) {}

    /**
     * What is missing before it may stand there.
     *
     * @return list<'doctors_yes'|'captions'>
     */
    public static function lacks(HealthVideo $video): array
    {
        return [
            ...($video->publisher_type === 'doctor' && ! $video->public_allowed ? ['doctors_yes'] : []),
            ...($video->has_speech && $video->caption_file_id === null ? ['captions'] : []),
        ];
    }

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_state_changed`: not published; 422 `website_not_allowed`, `captions_missing`
     */
    public function handle(User $staff, string $videoId, bool $isPublic): void
    {
        DB::transaction(function () use ($staff, $videoId, $isPublic): void {
            $video = $this->rows->lockWithoutVersion($staff, $videoId, 'readContent');
            if ($video->is_public === $isPublic) {
                return;
            }
            if ($isPublic) {
                if ($video->status !== 'published') {
                    throw VideoProblem::of('video_state_changed');
                }
                $lacks = self::lacks($video);
                if ($lacks !== []) {
                    throw VideoProblem::of($lacks[0] === 'captions' ? 'captions_missing' : 'website_not_allowed');
                }
            }

            // The query builder leaves `updated_at` alone, as the yes of the doctor does (AllowWebsite).
            HealthVideo::query()->toBase()->where('id', $video->id)->update(['is_public' => $isPublic]);
            $this->audit->audit($isPublic ? 'video.website_on' : 'video.website_off', $video, ['is_public' => ! $isPublic], ['is_public' => $isPublic]);
        }, 2);
    }
}
