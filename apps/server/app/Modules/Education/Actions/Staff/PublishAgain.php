<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Staff;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Education\Support\KnownFilm;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** A company video that was taken off comes back. A doctor's video never does so: the doctor sends it again. */
final class PublishAgain
{
    public function __construct(private readonly VideoRows $rows, private readonly Clock $clock, private readonly AuditLogger $audit) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_state_changed`, `film_gone`; `film_closed`: the same film was marked in another video
     */
    public function handle(User $staff, string $videoId): void
    {
        DB::transaction(function () use ($staff, $videoId): void {
            $video = $this->rows->lockWithoutVersion($staff, $videoId, 'moderate');
            if ($video->publisher_type === 'company' && $video->status === 'published') {
                // Pressed twice.
                return;
            }

            VideoStates::assertMove($video, 'published');
            if ($video->status !== 'unpublished') {
                throw VideoProblem::of('video_state_changed');
            }
            if (KnownFilm::isClosedNow($video)) {
                throw VideoProblem::of('film_closed');
            }
            $known = KnownFilm::forAudit($video);
            $video->update(['status' => 'published', 'published_at' => $this->clock->now(), 'unpublished_at' => null, 'unpublished_by' => null, 'unpublish_reason' => null]);
            $this->audit->audit('video.published', $video, ['status' => 'unpublished', ...array_map(fn (): null => null, $known)], ['status' => 'published', ...$known]);
        }, 2);
    }
}
