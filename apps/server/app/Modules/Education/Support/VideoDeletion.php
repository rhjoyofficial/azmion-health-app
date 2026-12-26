<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Audit\AuditLogger;
use App\Modules\Education\Actions\Upload\EndUpload;
use App\Modules\Education\Models\HealthVideo;

/**
 * The end of a whole video inside the transaction of its Action, which has asked who may and whether it may go: its row, and with it
 * its runs and versions. The files go after the commit. Its audit trail stays, and so do its uploads until the month is over: they count
 * for the monthly number.
 */
final class VideoDeletion
{
    public function __construct(
        private readonly VideoFiles $files,
        private readonly EndUpload $upload,
        private readonly AuditLogger $audit,
    ) {}

    /** Somebody may have decided about it or watched it, and its promise is a proof. A video of before the approval has no moment of sending. */
    public static function wasSent(HealthVideo $video): bool
    {
        return $video->submitted_at !== null || $video->published_at !== null || $video->statements()->exists();
    }

    /**
     * @param  HealthVideo  $video  locked
     * @param  list<string>  $busy  the states of a run that hold the video
     *
     * @throws VideoProblem 409 `video_state_changed`: work on its film is under way
     */
    public function remove(HealthVideo $video, array $busy): void
    {
        // Locked and then read: a run that begins now waits for us, and one that began a moment ago is seen.
        $run = $video->runs()->unfinished()->lockForUpdate()->first();
        if ($run !== null && in_array($run->status, $busy, true)) {
            throw VideoProblem::of('video_state_changed');
        }

        // The upload ends first: a piece that is arriving is finished then, and is in the list.
        $this->upload->ofVideo($video->id);
        $files = [...$this->files->ofFilm($video), ...$this->files->pieces($video->id)];

        $this->audit->audit('video.deleted', $video, $video->only(['publisher_type', 'status', 'language', 'duration_seconds']), []);
        $video->delete();
        $this->files->deleteAfterCommit($files, 'video_deleted');
    }
}
