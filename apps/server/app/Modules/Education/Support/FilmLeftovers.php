<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRendition;
use Throwable;

/**
 * A worker that is killed after it stored a file and before the row of the video named it leaves a film nobody knows. This finds such
 * files by their address in the store and deletes them. Call it only inside FilmFolder::alone(): nobody else stores films.
 */
final class FilmLeftovers
{
    /** A cover also comes from the page of the video, which stores it first and names it a moment later. */
    private const int COVER_MINUTES = 10;

    public function __construct(private readonly FileStore $files, private readonly Clock $clock) {}

    public function remove(string $videoId): void
    {
        $video = HealthVideo::query()->find($videoId);
        $known = [$video?->source_file_id, ...HealthVideoRendition::query()->where('video_id', $videoId)->pluck('file_id')->all()];

        $films = StoredFile::query()->where('bucket', Bucket::HealthVideos->value)
            ->where(fn ($q) => $q->whereRaw('object_key COLLATE "C" LIKE ?', ["videos/{$videoId}/source/%"])
                ->orWhereRaw('object_key COLLATE "C" LIKE ?', ["videos/{$videoId}/standard/%"])
                ->orWhereRaw('object_key COLLATE "C" LIKE ?', ["videos/{$videoId}/low\\_data/%"]))
            ->whereNotIn('id', array_values(array_filter($known)));
        $covers = StoredFile::query()->where('bucket', Bucket::PublicMedia->value)
            ->whereRaw('object_key COLLATE "C" LIKE ?', ["video-covers/{$videoId}/%"])
            ->where('created_at', '<', $this->clock->now()->subMinutes(self::COVER_MINUTES))
            ->whereNotIn('id', array_values(array_filter([$video?->cover_file_id, $video?->film_cover_file_id])));

        $ids = $films->whereNull('deleted_at')->pluck('id')->all();
        foreach ($covers->whereNull('deleted_at')->pluck('id') as $cover) {
            array_push($ids, ...StoreVideoCover::fileIds((string) $cover));
        }
        $this->delete($ids);
    }

    /**
     * What the store cannot do now is reported and found again by remove().
     *
     * @param  array<array-key, mixed>  $ids
     */
    public function delete(array $ids): void
    {
        foreach (StoredFile::query()->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('id')->get() as $file) {
            try {
                $this->files->delete($file, 'film_leftover');
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
