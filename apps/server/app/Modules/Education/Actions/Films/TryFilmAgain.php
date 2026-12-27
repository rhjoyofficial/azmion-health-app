<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Films;

use App\Core\Audit\AuditLogger;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Education\Jobs\StartFilmRunsJob;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Support\FailCode;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** "Try again": staff send a failed film through the cutter once more, from the stored original (plan-WP-23 decision 7). */
final class TryFilmAgain
{
    public function __construct(private readonly VideoRows $rows, private readonly AuditLogger $audit) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `nothing_to_try`: it did not fail (any more), its film was never stored, or its film is closed
     */
    public function handle(User $staff, string $videoId): void
    {
        DB::transaction(function () use ($staff, $videoId): void {
            $video = $this->rows->lockWithoutVersion($staff, $videoId, 'moderate');
            // A closed film would end the same way every time.
            if ($video->status !== 'failed' || $video->fail_code === FailCode::FilmClosed->value || StoredFile::query()->whereKey($video->source_file_id)->whereNull('deleted_at')->doesntExist()) {
                throw VideoProblem::of('nothing_to_try');
            }
            VideoStates::assertMove($video, 'processing');

            $before = $video->fail_code;
            $video->update(['status' => 'processing', 'fail_code' => null]);
            HealthVideoRun::query()->create(['video_id' => $video->id, 'status' => 'waiting']);
            $this->audit->audit('video.film_tried_again', $video, ['fail_code' => $before], ['fail_code' => null]);
            DB::afterCommit(static fn () => StartFilmRunsJob::dispatch());
        }, 2);
    }
}
