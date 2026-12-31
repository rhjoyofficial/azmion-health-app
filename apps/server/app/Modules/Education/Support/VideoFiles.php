<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Jobs\DeleteVideoFilesJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRendition;
use Illuminate\Support\Facades\DB;

/**
 * The files of a health video and their end (plan-WP-23 decisions 10 and 26). The Action first takes the ids out of the rows, then
 * hands them over here: the store is called after the commit, so a change that is rolled back has lost nothing.
 */
final class VideoFiles
{
    /** A piece has 8 MB and a film up to 250 of them: a job stays short, and a failed one is tried again without the others. */
    private const int A_JOB = 50;

    /**
     * Everything that belongs to the film the video has now: the original, both versions, the subtitles, the cover
     * and the picture out of the film, each with its copies.
     * Read it BEFORE the rows are emptied ("another film", the deletion of a video that was never sent).
     *
     * @return list<string>
     */
    public function ofFilm(HealthVideo $video): array
    {
        return array_values(array_unique(array_filter([
            $video->source_file_id,
            $video->caption_file_id,
            ...HealthVideoRendition::query()->where('video_id', $video->id)->whereNotNull('file_id')->pluck('file_id')->all(),
            ...array_merge(...array_map(StoreVideoCover::fileIds(...), array_values(array_filter([$video->cover_file_id, $video->film_cover_file_id])))),
        ])));
    }

    /**
     * The pieces of every upload of this video, also those a clean-up could not delete yet. For the end of the whole video; after a
     * film was stored or an upload ended, the owner of that step deletes its pieces.
     *
     * @return list<string>
     */
    public function pieces(string $videoId): array
    {
        return array_values(DB::table('health_video_upload_pieces as p')->join('health_video_uploads as u', 'u.id', '=', 'p.upload_id')
            ->where('u.video_id', $videoId)->pluck('p.file_id')->map(fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * The change is saved when the files go, so a store that does not answer must not turn it into an error: a job deletes them and
     * tries again (DeleteVideoFilesJob).
     *
     * @param  array<array-key, string|null>  $fileIds  an id that is empty, unknown or deleted already is passed over
     * @param  string  $reason  one word for the audit row, never what somebody typed
     */
    public function deleteAfterCommit(array $fileIds, string $reason): void
    {
        $ids = array_values(array_unique(array_filter($fileIds)));
        if ($ids === []) {
            return;
        }
        DB::afterCommit(static function () use ($ids, $reason): void {
            foreach (array_chunk($ids, self::A_JOB) as $some) {
                DeleteVideoFilesJob::dispatch($some, $reason);
            }
        });
    }
}
