<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Actions\Upload\EndUpload;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRendition;
use App\Modules\Education\Support\ChangeableVideo;
use App\Modules\Education\Support\UnfinishedVideos;
use App\Modules\Education\Support\VideoFiles;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoSide;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * "Another film" (plan-WP-23 decisions 3 and 26): the film goes with its cover and its subtitles, title and text stay, and the video
 * begins again. While a film is still on its way only that upload ends; its pieces go with the clean-up of the uploads.
 */
final class ChooseAnotherFilm
{
    public function __construct(
        private readonly ChangeableVideo $videos,
        private readonly UnfinishedVideos $unfinished,
        private readonly EndUpload $upload,
        private readonly VideoFiles $files,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 409 `video_state_changed` (nothing to throw away, or it is being prepared), `too_many_unfinished`
     * @throws StaleWrite 409 or 412
     */
    public function handle(User $user, VideoSide $side, string $videoId, ?string $version): void
    {
        DB::transaction(function () use ($user, $side, $videoId, $version): void {
            $video = $this->videos->lock($user, $side, $videoId, $version);
            if ($video->status === 'draft') {
                $this->stopUpload($video);

                return;
            }

            VideoStates::assertMove($video, 'draft');
            if ($video->runs()->unfinished()->exists()) {
                throw VideoProblem::of('video_state_changed');
            }
            if (! in_array($video->status, VideoStates::UNFINISHED, true)) {
                // Before the film is thrown away, not after it: with no place left the doctor could not send another one.
                $this->unfinished->assertRoom($video->uploaded_by, $side);
            }

            $files = $this->files->ofFilm($video);
            $before = $video->only(['status', 'duration_seconds']);
            $video->update([
                'status' => 'draft', 'source_file_id' => null, 'duration_seconds' => null, 'cover_file_id' => null, 'film_cover_file_id' => null,
                'caption_file_id' => null,
                'fail_code' => null, 'source_removed_at' => null, 'reviewed_at' => null, 'reviewed_by' => null, 'review_note' => null,
            ]);
            // The versions are locked until the video has left its state.
            HealthVideoRendition::query()->where('video_id', $video->id)->delete();
            $this->upload->ofVideo($video->id);
            $this->audit->audit('video.film_removed', $video, $before, $video->only(['status', 'duration_seconds']));
            $this->files->deleteAfterCommit($files, 'another_film');
        }, 2);
    }

    private function stopUpload(HealthVideo $video): void
    {
        if (! $video->uploads()->whereIn('status', ['open', 'complete'])->exists()) {
            throw VideoProblem::of('video_state_changed');
        }
        $this->upload->ofVideo($video->id);
    }
}
