<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Staff;

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Support\ShownPerson;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * "A person is shown who may not be shown", said about a video that is off already (plan-WP-23 decision 31): its doctor took it off
 * alone, or staff learned it later. A film that was sent before and that the doctor has back is reached too, and goes to `rejected`.
 * While somebody sends it back or takes it off, the tick on that answer does the same.
 *
 * Sent twice it is done once. The clean-up of unused videos may have taken the files a moment before: the page is old then, but the
 * video can become nothing else any more, so the version is not asked and the mark still tells why.
 */
final class MarkShownPerson
{
    public function __construct(private readonly VideoRows $rows, private readonly ShownPerson $shown) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_state_changed`: it is not off, or its film was never sent
     * @throws StaleWrite 409 or 412
     */
    public function handle(User $staff, string $videoId, string $reason, ?string $version): void
    {
        DB::transaction(function () use ($staff, $videoId, $reason, $version): void {
            $video = $this->rows->lockWithoutVersion($staff, $videoId, 'moderate');
            if ($video->person_shown_at !== null) {
                return;
            }
            if (! ShownPerson::mayBeSaidOf($video)) {
                throw VideoProblem::of('video_state_changed');
            }
            if ($video->files_removed_at === null) {
                ETag::check('health_videos', $video->id, $version);
            }

            $this->shown->mark($video, $reason);
            VideoNotices::toDoctor($video, VideoNotices::TAKEN_OFF);
        }, 2);
    }
}
