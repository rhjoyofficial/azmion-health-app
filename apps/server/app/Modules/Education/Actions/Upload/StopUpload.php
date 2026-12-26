<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Upload;

use App\Models\User;
use App\Modules\Education\Support\VideoProblem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The film on its way is the wrong one (plan-WP-23 decision 1). It is thrown away, so this video takes another film at once and the
 * other videos of the person are not held up. Without an upload there is nothing to do: the page may have asked before, and the
 * answer got lost.
 */
final class StopUpload
{
    public function __construct(private readonly UploadDoor $door, private readonly EndUpload $end) {}

    /**
     * @param  string  $ability  UploadDoor::DOCTOR or UploadDoor::STAFF
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_state_changed`: the film is whole; `upload_of_somebody_else`
     */
    public function handle(User $user, string $videoId, string $ability): void
    {
        DB::transaction(function () use ($user, $videoId, $ability): void {
            $video = $this->door->lock($user, $videoId, $ability);
            if ($video->status === 'processing') {
                throw VideoProblem::of('video_state_changed');
            }

            $open = $video->uploads()->where('status', 'open')->first();
            if ($open !== null && $open->user_id !== $user->id) {
                throw VideoProblem::of('upload_of_somebody_else');
            }
            $this->end->ofVideo($video->id);
        }, 2);
    }
}
