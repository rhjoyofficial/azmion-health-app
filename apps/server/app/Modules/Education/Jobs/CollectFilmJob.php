<?php

declare(strict_types=1);

namespace App\Modules\Education\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\FilmBoxes;
use App\Core\Files\FilmRefused;
use App\Core\Files\ObjectPath;
use App\Core\Ids\SystemActor;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Education\Actions\Films\EndFilmRun;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRendition;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Models\HealthVideoStatement;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\FailCode;
use App\Modules\Education\Support\FilmFolder;
use App\Modules\Education\Support\FilmLeftovers;
use App\Modules\Education\Support\FilmResults;
use App\Modules\Education\Support\KnownFilm;
use App\Modules\Education\Support\VideoNotices;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Takes what the cutter made, checks it, stores it and moves the video on (plan-WP-23 decisions 7 and 9): a doctor's video is `ready`,
 * a company video is `published`, and in the same transaction the promises of its uploader become a row (decision 35).
 *
 * A result that is not believed ends the run for good. A store that does not answer does not: the results stay in the folder and
 * StartFilmRunsJob sends this job again. What was stored without reaching the video is deleted.
 */
final class CollectFilmJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(private readonly string $runId, private readonly int $try)
    {
        $this->onQueue(QueueName::Media);
    }

    public function handle(FilmFolder $folder, FileStore $files, StoreVideoCover $covers, FilmLeftovers $leftovers, EndFilmRun $end, AuditLogger $audit, Clock $clock): void
    {
        $folder->alone(function () use ($folder, $files, $covers, $leftovers, $end, $audit, $clock): void {
            $run = HealthVideoRun::query()->whereKey($this->runId)->where('status', 'checking')->where('tries', $this->try)->first();
            $video = $run === null ? null : HealthVideo::query()->find($run->video_id);
            if ($run === null || $video === null) {
                return;
            }
            $order = $folder->order();
            if ($order === null || ! $order->isOf($run) || $folder->sign('done', $run) === null) {
                $end->lost($run);

                return;
            }

            $stored = [];
            $isOnVideo = false;
            try {
                $results = FilmResults::take($folder, $order, $run, $folder->makePrivate());
                foreach (['standard' => $results->standard, 'low_data' => $results->lowData] as $kind => $path) {
                    $stored[$kind] = $this->store($files, ObjectPath::healthVideoRendition($video->id, $kind), $path);
                }
                if ($video->cover_file_id === null) {
                    $stored['cover'] = $covers->handle($video->id, File::get($results->cover), SystemActor::ID)->id;
                }
                $isOnVideo = $end->done($run, function (HealthVideo $video) use ($results, $stored, $audit, $clock): void {
                    $this->writeVersion($video, 'standard', $stored['standard'], $results->standardFilm);
                    $this->writeVersion($video, 'low_data', $stored['low_data'], $results->lowDataFilm);
                    $this->moveOn($video, $results->standardFilm, $stored['cover'] ?? null, $audit, $clock);
                });
            } catch (FilmRefused|FileRefused $e) {
                // Which rule it was is for us; it names nothing of the film.
                Log::warning('film.result_refused', ['run' => $run->id, 'rule' => $e->getMessage()]);
                $end->failed($run, FailCode::ResultRefused);
            } finally {
                $folder->removePrivate();
                $this->deleteUnused($video->id, $stored, $isOnVideo, $leftovers);
            }
        });
    }

    private function store(FileStore $files, ObjectPath $to, string $path): string
    {
        $film = fopen($path, 'rb') ?: throw new RuntimeException('A copy of a result cannot be read.');
        try {
            return $files->storeGenerated($to, $film, HealthVideo::STREAM_MIME, createdBy: SystemActor::ID)->id;
        } finally {
            fclose($film);
        }
    }

    /** @param  'standard'|'low_data'  $kind */
    private function writeVersion(HealthVideo $video, string $kind, string $fileId, FilmBoxes $film): void
    {
        HealthVideoRendition::query()->updateOrCreate(['video_id' => $video->id, 'kind' => $kind], [
            'file_id' => $fileId, 'height' => $film->shortSide(), 'status' => 'ready', 'error' => null,
            'bitrate_kbps' => max(1, intdiv($film->bytes * 8, max(1, $film->milliseconds))),
        ]);
    }

    private function moveOn(HealthVideo $video, FilmBoxes $film, ?string $coverId, AuditLogger $audit, Clock $clock): void
    {
        $seconds = max(1, intdiv($film->milliseconds + 500, 1000));
        // Whoever chose a cover while the film was cut keeps it.
        $video->update(['duration_seconds' => $seconds, 'cover_file_id' => $video->cover_file_id ?? $coverId]);
        $audit->audit('video.film_ready', $video, ['duration_seconds' => null], ['duration_seconds' => $seconds]);

        if ($video->publisher_type === 'doctor') {
            $video->update(['status' => 'ready']);
            VideoNotices::toDoctor($video, VideoNotices::READY);

            return;
        }
        $this->writePromise($video);
        $video->update(['status' => 'published', 'published_at' => $clock->now(), 'unpublished_at' => null, 'unpublished_by' => null, 'unpublish_reason' => null]);
        // Nobody looks at a company film before it is seen, so the row says what staff did with the same film before (decision 18).
        $known = KnownFilm::forAudit($video);
        $audit->audit('video.published', $video, ['status' => 'processing', ...array_map(fn (): null => null, $known)], ['status' => 'published', ...$known]);
    }

    /** The promises of a company film were given before it went up; without them it is never published. */
    private function writePromise(HealthVideo $video): void
    {
        $upload = HealthVideoUpload::query()->where('video_id', $video->id)->where('status', 'used')->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($upload === null || $upload->wording_version === null) {
            throw new LogicException('A company film without the promises of its uploader.');
        }
        HealthVideoStatement::query()->create([
            'video_id' => $video->id, 'user_id' => $upload->user_id, 'source_file_id' => $video->source_file_id,
            'wording_version' => $upload->wording_version, 'accepted_at' => $upload->promised_at,
        ]);
    }

    /** @param  array<string, string>  $stored */
    private function deleteUnused(string $videoId, array $stored, bool $isOnVideo, FilmLeftovers $leftovers): void
    {
        try {
            $ids = $isOnVideo ? [] : [$stored['standard'] ?? null, $stored['low_data'] ?? null];
            $cover = $stored['cover'] ?? null;
            if ($cover !== null && HealthVideo::query()->whereKey($videoId)->where('cover_file_id', $cover)->doesntExist()) {
                array_push($ids, ...StoreVideoCover::fileIds($cover));
            }
            $leftovers->delete(array_filter($ids));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
