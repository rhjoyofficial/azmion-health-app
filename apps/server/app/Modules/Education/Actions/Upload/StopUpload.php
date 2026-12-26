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
 *
 * The page asks a question before a part that has arrived is thrown away, but only the server knows what has: another tab may be
 * sending. So the page says what it believes, and when more is there nothing happens and the answer says how much. An upload of which
 * nothing arrived goes altogether, so a wrong press costs none of the films of the month (decision 4), as with a file that is no film.
 */
final class StopUpload
{
    public function __construct(
        private readonly UploadDoor $door,
        private readonly EndUpload $end,
        private readonly UploadTime $time,
    ) {}

    /**
     * @param  string  $ability  UploadDoor::DOCTOR or UploadDoor::STAFF
     * @param  int  $known  as many bytes as the person was asked about
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_state_changed`: the film is whole; `upload_of_somebody_else`; `more_has_arrived` with what is there
     */
    public function handle(User $user, string $videoId, string $ability, int $known): void
    {
        DB::transaction(function () use ($user, $videoId, $ability, $known): void {
            $video = $this->door->lock($user, $videoId, $ability);
            if ($video->status === 'processing') {
                throw VideoProblem::of('video_state_changed');
            }

            $open = $video->uploads()->where('status', 'open')->first();
            if ($open === null) {
                return;
            }
            if ($open->user_id !== $user->id) {
                throw VideoProblem::of('upload_of_somebody_else');
            }

            // Ended first and counted after: a piece that is being written waits here, and one that was faster is seen.
            $this->end->ofVideo($video->id);
            $arrived = (int) $open->arrived()->sum('size_bytes');
            if ($arrived > $known) {
                throw VideoProblem::of('more_has_arrived', facts: [
                    'arrivedBytes' => $arrived, 'sizeBytes' => $open->size_bytes, 'expiresAt' => $this->time->endsAt($open)->toIso8601ZuluString(),
                ]);
            }
            if ($arrived === 0) {
                $open->delete();
            }
        }, 2);
    }
}
