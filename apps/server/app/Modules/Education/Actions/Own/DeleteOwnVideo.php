<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Support\VideoDeletion;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** A doctor deletes a video that was never sent (plan-WP-23 decision 12). One that was sent keeps its promise and its answers. */
final class DeleteOwnVideo
{
    public function __construct(private readonly VideoRows $rows, private readonly VideoDeletion $deletion) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 403 `doctor_suspended`; 409 `video_was_sent`, `video_state_changed`: the film is being cut now
     * @throws StaleWrite 409 or 412
     */
    public function handle(User $doctor, string $videoId, ?string $version): void
    {
        DB::transaction(function () use ($doctor, $videoId, $version): void {
            $this->rows->assertMayPublish($doctor);
            $video = $this->rows->lock($doctor, $videoId, 'changeOwn', $version);
            if (VideoDeletion::wasSent($video)) {
                throw VideoProblem::of('video_was_sent');
            }

            $this->deletion->remove($video, HealthVideoRun::ACTIVE);
        }, 2);
    }
}
