<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use App\Modules\Doctors\Support\ErasureHold;
use App\Modules\Education\Models\HealthVideo;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Takes everything that can be seen or heard of a video that is `rejected` or `unpublished`, and leaves its row (plan-WP-23
 * decisions 26 and 31): the original, both versions, the cover, the subtitles and pieces that are left. The promises, the reviews and
 * the SHA-256 in `files` stay as proof. The only way to do it, so that the two jobs that need it never do half of it each:
 * RemoveShownFilmsJob and the clean-up of unused videos (WP-23b).
 *
 * One transaction, with the row locked: whoever marks, opens or removes the video meanwhile waits. When the store fails in the
 * middle, every row still says "not removed", and the next run does the whole video again.
 */
final class FilmRemoval
{
    public function __construct(
        private readonly VideoFiles $files,
        private readonly FileStore $store,
        private readonly ErasureHold $holds,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $reason  one word for the audit row of each file
     * @param  Closure(HealthVideo): bool  $isDue  asked on the locked row: what the job saw before may have changed
     * @return bool false: nothing was done, because it was done before, is not due any more, or a legal hold stands
     */
    public function remove(string $videoId, string $reason, Closure $isDue): bool
    {
        return DB::transaction(function () use ($videoId, $reason, $isDue): bool {
            $video = HealthVideo::query()->whereKey($videoId)->whereNull('files_removed_at')->lockForUpdate()->first();
            if ($video === null || ! $isDue($video) || $this->holds->blocks($video->uploaded_by)) {
                return false;
            }

            $ids = [...$this->files->ofFilm($video), ...$this->files->pieces($video->id)];
            foreach (StoredFile::query()->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('id')->get() as $file) {
                $this->store->delete($file, $reason);
            }

            $now = $this->clock->now();
            $video->renditions()->delete();
            $video->update([
                'cover_file_id' => null, 'film_cover_file_id' => null, 'caption_file_id' => null,
                'source_removed_at' => $video->source_removed_at ?? $now, 'files_removed_at' => $now,
            ]);
            $this->audit->audit('video.files_removed', $video, ['files_removed_at' => null], ['files_removed_at' => $now->toIso8601ZuluString('microsecond')]);

            return true;
        });
    }

    /**
     * The original of a published video, kept so that a better version can be cut from it (`videos.source_keep_days`). The row still names
     * it: its SHA-256 is how the same film is known again.
     *
     * @param  string  $reason  one word for the audit row of the file
     * @param  Closure(HealthVideo): bool  $isDue  asked on the locked row
     */
    public function removeSource(string $videoId, string $reason, Closure $isDue): bool
    {
        return DB::transaction(function () use ($videoId, $reason, $isDue): bool {
            $video = HealthVideo::query()->whereKey($videoId)->whereNull('source_removed_at')->lockForUpdate()->first();
            if ($video === null || ! $isDue($video) || $this->holds->blocks($video->uploaded_by)) {
                return false;
            }
            $file = StoredFile::query()->whereKey($video->source_file_id)->whereNull('deleted_at')->first();
            if ($file !== null) {
                $this->store->delete($file, $reason);
            }
            $now = $this->clock->now();
            $video->update(['source_removed_at' => $now]);
            $this->audit->audit('video.source_removed', $video, ['source_removed_at' => null], ['source_removed_at' => $now->toIso8601ZuluString('microsecond')]);

            return true;
        });
    }
}
