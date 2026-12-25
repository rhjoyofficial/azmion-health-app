<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The doctor takes an own published video off, also while suspended. The reason stands on the row and in no audit row: it is free
 * text and may name an illness.
 */
final class WithdrawVideo
{
    public function __construct(private readonly VideoRows $rows, private readonly Clock $clock, private readonly AuditLogger $audit) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_state_changed`: it is not published, or staff were faster
     */
    public function handle(User $doctor, string $videoId, string $reason): void
    {
        DB::transaction(function () use ($doctor, $videoId, $reason): void {
            $video = $this->rows->lockWithoutVersion($doctor, $videoId, 'viewOwn');
            if ($video->status === 'unpublished' && $video->unpublished_by === $doctor->id) {
                // Pressed twice: the first reason stays.
                return;
            }

            VideoStates::assertMove($video, 'unpublished');
            $video->update([
                'status' => 'unpublished', 'is_public' => false,
                'unpublished_at' => $this->clock->now(), 'unpublished_by' => $doctor->id, 'unpublish_reason' => $reason,
            ]);
            $this->audit->audit('video.withdrawn', $video, ['status' => 'published'], ['status' => 'unpublished']);
        }, 2);
    }
}
