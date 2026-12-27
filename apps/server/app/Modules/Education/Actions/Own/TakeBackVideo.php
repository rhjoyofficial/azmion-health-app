<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Back from the approval (plan-WP-23 decision 12), also while suspended. A reviewer who has the page open gets 409 `stale_write`: the
 * version has moved.
 */
final class TakeBackVideo
{
    public function __construct(private readonly VideoRows $rows, private readonly AuditLogger $audit) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_state_changed`: it was decided meanwhile
     */
    public function handle(User $doctor, string $videoId): void
    {
        DB::transaction(function () use ($doctor, $videoId): void {
            $video = $this->rows->lockWithoutVersion($doctor, $videoId, 'viewOwn');
            if ($video->status === 'ready') {
                // Pressed twice.
                return;
            }
            if ($video->status !== 'in_review') {
                throw VideoProblem::of('video_state_changed');
            }

            VideoStates::assertMove($video, 'ready');
            $video->update(['status' => 'ready']);
            $this->audit->audit('video.taken_back', $video, ['status' => 'in_review'], ['status' => 'ready']);
        }, 2);
    }
}
