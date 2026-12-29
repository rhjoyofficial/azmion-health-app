<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Staff;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Education\Models\HealthVideoStatement;
use App\Modules\Education\Support\ShownPerson;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Staff take a published video off (plan-WP-23 decisions 14 and 31). The doctor reads the reason on the page of the video; the
 * notice and the audit row do not hold it.
 *
 * The tick "a person is shown" is never lost: when somebody was faster with taking off, the film is closed all the same.
 */
final class UnpublishVideo
{
    public function __construct(
        private readonly VideoRows $rows,
        private readonly ShownPerson $shown,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_state_changed`, `film_gone`
     */
    public function handle(User $staff, string $videoId, string $reason, bool $isPersonShown): void
    {
        DB::transaction(function () use ($staff, $videoId, $reason, $isPersonShown): void {
            $video = $this->rows->lockWithoutVersion($staff, $videoId, 'moderate');
            if ($video->status === 'unpublished') {
                if ($isPersonShown && $video->person_shown_at === null) {
                    // The reason on the row is that of whoever was faster.
                    $this->shown->mark($video, $reason);
                    VideoNotices::toDoctor($video, VideoNotices::TAKEN_OFF);
                } elseif (! $isPersonShown && $video->unpublished_by !== $staff->id) {
                    throw VideoProblem::of('video_state_changed');
                }

                return;
            }

            VideoStates::assertMove($video, 'unpublished');
            $now = $this->clock->now();
            $video->update([
                'status' => 'unpublished', 'is_public' => false,
                'unpublished_at' => $now, 'unpublished_by' => $staff->id, 'unpublish_reason' => $reason,
            ]);
            // At the film as well, where no later approval empties it (KnownFilm).
            HealthVideoStatement::query()->where('video_id', $video->id)->where('source_file_id', $video->source_file_id)->whereNull('taken_off_at')
                ->update(['taken_off_at' => $now]);
            $this->audit->audit('video.unpublished', $video, ['status' => 'published'], ['status' => 'unpublished']);
            if ($isPersonShown) {
                $this->shown->mark($video);
            }
            VideoNotices::toDoctor($video, VideoNotices::TAKEN_OFF);
        }, 2);
    }
}
