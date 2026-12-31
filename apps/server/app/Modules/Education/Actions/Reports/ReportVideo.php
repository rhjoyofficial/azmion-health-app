<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Reports;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Education\Actions\Watch\ReadVideos;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReport;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A viewer reports a video (plan-WP-23 decision 23). Nothing comes off by itself. The name stands in the row alone, for the rule of one
 * open report and for data rights: no audit row and no notice is written with it.
 */
final class ReportVideo
{
    /** The migration 023100 holds the same words. */
    public const array REASONS = ['person_shown', 'unsafe_advice', 'wrong_information', 'advertising', 'copyright', 'offensive', 'not_health', 'other'];

    /** Staff hear of these at once, and they stand on top of the page. */
    public const array URGENT = ['person_shown', 'unsafe_advice'];

    public function __construct(private readonly ReadVideos $videos, private readonly Clock $clock) {}

    /**
     * @throws NotFoundHttpException 404: not shown to this person now
     * @throws VideoProblem 409 `already_reported`
     */
    public function handle(User $user, string $videoId, string $reason, ?string $note): void
    {
        if (! $this->videos->isShown($videoId)) {
            throw new NotFoundHttpException;
        }

        DB::transaction(function () use ($user, $videoId, $reason, $note): void {
            // One report after the other for a video: two at the same moment are one notice, and an answer never misses one.
            $video = HealthVideo::query()->whereKey($videoId)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
            $open = HealthVideoReport::query()->where('video_id', $video->id)->where('status', 'open');
            if ((clone $open)->where('reporter_user_id', $user->id)->exists()) {
                throw VideoProblem::of('already_reported');
            }
            $isFirst = ! $open->where('reason', $reason)->exists();

            HealthVideoReport::query()->create(['video_id' => $video->id, 'reporter_user_id' => $user->id, 'reason' => $reason, 'note' => $note, 'status' => 'open', 'created_at' => $this->clock->now()]);
            if ($isFirst && in_array($reason, self::URGENT, true)) {
                VideoNotices::toModerators($video);
            }
        }, 2);
    }
}
