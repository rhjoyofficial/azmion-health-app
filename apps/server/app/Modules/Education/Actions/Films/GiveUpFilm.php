<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Films;

use App\Models\User;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * "Give up": staff stop a film that is stuck, in whatever step it is (plan-WP-23 decision 7). The run ends at once, so the page and the
 * doctor know it. The web server cannot write into the folder of the films: the job that is sent takes `go` away, the cutter stops
 * within seconds, and no other film begins before it says that it has nothing to do.
 */
final class GiveUpFilm
{
    public function __construct(private readonly VideoRows $rows, private readonly EndFilmRun $end) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_state_changed`: there is nothing under way
     */
    public function handle(User $staff, string $videoId): void
    {
        DB::transaction(function () use ($staff, $videoId): void {
            $video = $this->rows->lockWithoutVersion($staff, $videoId, 'moderate');
            $run = HealthVideoRun::query()->where('video_id', $video->id)->unfinished()->lockForUpdate()->first();
            if ($run !== null) {
                $this->end->givenUp($video, $run, $staff);
            } elseif ($video->status !== 'failed' || $video->fail_code !== 'given_up') {
                throw VideoProblem::of('video_state_changed');
            }
            // Pressed twice it is done once.
        }, 2);
    }
}
