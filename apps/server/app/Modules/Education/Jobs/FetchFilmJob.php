<?php

declare(strict_types=1);

namespace App\Modules\Education\Jobs;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Models\HealthVideoUploadPiece;
use App\Modules\Education\Support\FilmFolder;
use App\Modules\Education\Support\FilmLeftovers;
use App\Modules\Education\Support\FilmOrder;
use App\Modules\Education\Support\VideoFiles;
use Generator;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Brings one film to the cutter (plan-WP-23 decision 7). The first time it puts the pieces together and stores them as the original,
 * BEFORE the cutter has seen the film: what a taken-over cutter does to its folder changes nothing. Later tries begin at the original.
 *
 * It names its run and try, so a job that comes late does nothing. A store that does not answer, or a piece that is not what arrived,
 * is an error here and no end: StartFilmRunsJob finds the run standing still and gives it its next try.
 */
final class FetchFilmJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** Nobody plays an original, so it does not call itself a film. */
    private const string ORIGINAL_MIME = 'application/octet-stream';

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(private readonly string $runId, private readonly int $try)
    {
        $this->onQueue(QueueName::Media);
    }

    public function handle(FilmFolder $folder, FileStore $files, FilmLeftovers $leftovers, VideoFiles $videoFiles, SettingsService $settings, Clock $clock): void
    {
        $folder->alone(function () use ($folder, $files, $leftovers, $videoFiles, $settings, $clock): void {
            $run = $this->run()->first();
            $video = $run === null ? null : HealthVideo::query()->find($run->video_id);
            if ($run === null || $video === null) {
                return;
            }
            $leftovers->remove($video->id);

            if ($video->source_file_id !== null) {
                $original = StoredFile::query()->findOrFail($video->source_file_id);
                $laid = $folder->layFilm($files->chunks($original));
                self::must($laid === ['bytes' => $original->size_bytes, 'sha256' => $original->sha256]);
            } elseif (! $this->storeOriginal($video, $folder, $files, $leftovers, $videoFiles)) {
                return;
            }

            $folder->layOrder(FilmOrder::of($run, $settings));
            // The row first: a killed worker leaves a run that cuts without `go`, and that is found.
            if ($this->run()->update(['status' => 'cutting', 'cutting_at' => $clock->now()]) === 1) {
                $folder->start();
            }
        });
    }

    /** @return bool false: staff gave up meanwhile */
    private function storeOriginal(HealthVideo $video, FilmFolder $folder, FileStore $files, FilmLeftovers $leftovers, VideoFiles $videoFiles): bool
    {
        $upload = HealthVideoUpload::query()->where('video_id', $video->id)->where('status', 'complete')->first()
            ?? throw new RuntimeException('A run without an upload.');
        $laid = $folder->layFilm($this->pieces($upload, $files));
        self::must($laid['bytes'] === $upload->size_bytes);

        $film = $folder->film();
        try {
            $original = $files->storeGenerated(ObjectPath::healthVideoSource($video->id), $film, self::ORIGINAL_MIME, createdBy: $upload->user_id);
        } finally {
            fclose($film);
        }
        $isKept = DB::transaction(function () use ($video, $upload, $original, $videoFiles): bool {
            $locked = HealthVideo::query()->whereKey($video->id)->whereNull('source_file_id')->lockForUpdate()->first();
            if ($locked === null || $this->run()->lockForUpdate()->first() === null) {
                return false;
            }
            $locked->update(['source_file_id' => $original->id]);
            $upload->update(['status' => 'used', 'waiting_since' => null]);
            // What the store cannot delete now, EndOldUploadsJob finds by its address.
            $videoFiles->deleteAfterCommit(HealthVideoUploadPiece::query()->where('upload_id', $upload->id)->pluck('file_id')->all(), 'film_stored');

            return true;
        }, 2);
        if (! $isKept) {
            $leftovers->delete([$original->id]);
        }

        return $isKept;
    }

    /** The film, piece after piece, each one checked against what arrived. @return Generator<int, string> */
    private function pieces(HealthVideoUpload $upload, FileStore $files): Generator
    {
        $next = 1;
        foreach (HealthVideoUploadPiece::query()->with('file')->where('upload_id', $upload->id)->orderBy('number')->get() as $piece) {
            self::must($piece->number === $next++ && $piece->file !== null);
            $hash = hash_init('sha256');
            foreach ($files->chunks($piece->file) as $chunk) {
                hash_update($hash, $chunk);
                yield $chunk;
            }
            self::must(hash_final($hash, true) === $piece->sha256);
        }
        self::must($next === $upload->pieces + 1);
    }

    /** @return Builder<HealthVideoRun> this run, while it is in this try and in this step */
    private function run(): Builder
    {
        return HealthVideoRun::query()->whereKey($this->runId)->where('status', 'fetching')->where('tries', $this->try);
    }

    private static function must(bool $isSo): void
    {
        if (! $isSo) {
            throw new RuntimeException('What the store gave back is not the film that arrived.');
        }
    }
}
