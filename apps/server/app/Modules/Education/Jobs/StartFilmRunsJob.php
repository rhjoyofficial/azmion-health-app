<?php

declare(strict_types=1);

namespace App\Modules\Education\Jobs;

use App\Core\Files\Models\StoredFile;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Education\Actions\Films\EndFilmRun;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\FailCode;
use App\Modules\Education\Support\FilmFolder;
use App\Modules\Education\Support\FilmLeftovers;
use App\Modules\Education\Support\FilmRoom;
use App\Modules\Education\Support\VideoProblem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Looks after the films, every minute and after each end of a run (plan-WP-23 decision 7). Nobody stands beside a running cutter:
 * this job reads its signs. With a film under way it takes the next step or ends the run; without one it empties the folder and
 * begins with the film that waits longest.
 *
 * Everything is read from the table and the folder, so after a crash, a restart or a release the next minute goes on.
 */
final class StartFilmRunsJob implements ShouldQueue
{
    use Queueable;

    /** A step that writes nothing for so long has lost its worker: while one works, it holds FilmFolder::alone(). */
    private const int STILL_MINUTES = 3;

    /** The cutter's own limit is 10 minutes and 8 times the film (cut.sh); it is lost 5 minutes after that. */
    private const int CUT_SECONDS = 15 * 60;

    private const int CUT_TIMES = 8;

    /** The store was away while the results were ready: so long they wait, then the film is cut again. */
    private const int RESULTS_WAIT_MINUTES = 60;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct()
    {
        $this->onQueue(QueueName::Media);
    }

    public function handle(FilmFolder $folder, EndFilmRun $end, FilmRoom $room, FilmLeftovers $leftovers, SettingsService $settings, Clock $clock): void
    {
        // The next job is sent when the folder is free again: it wants it for itself.
        $next = $folder->alone(function () use ($folder, $end, $room, $leftovers, $settings, $clock): FetchFilmJob|CollectFilmJob|null {
            $run = HealthVideoRun::query()->active()->first();

            return match ($run?->status) {
                null => $this->begin($folder, $room, $leftovers, $clock),
                'fetching' => $this->isStill($run, $clock) ? $this->lost($end, $run) : null,
                'cutting' => $this->look($folder, $end, $run, $settings, $clock),
                default => $this->collectAgain($folder, $end, $run, $settings, $clock),
            };
        });
        if ($next !== null) {
            dispatch($next);
        }
    }

    private function begin(FilmFolder $folder, FilmRoom $room, FilmLeftovers $leftovers, Clock $clock): ?FetchFilmJob
    {
        // First of all `go` goes, or a cutter that works for nobody would never stop.
        if (! $folder->clear() || ! $folder->isIdle()) {
            return null;
        }
        // Once more: until it said that it has nothing to do, it could still write.
        $folder->clear();
        foreach (HealthVideoRun::query()->where('ended_at', '>', $clock->now()->subHour())->distinct()->pluck('video_id') as $videoId) {
            $leftovers->remove((string) $videoId);
        }

        $first = HealthVideoRun::query()->where('status', 'waiting')->orderBy('created_at')->orderBy('id')->first();
        if ($first === null) {
            return null;
        }
        try {
            return DB::transaction(function () use ($first, $room, $clock): ?FetchFilmJob {
                $video = HealthVideo::query()->whereKey($first->video_id)->lockForUpdate()->first();
                $run = HealthVideoRun::query()->whereKey($first->id)->where('status', 'waiting')->lockForUpdate()->first();
                if ($video === null || $run === null) {
                    return null;
                }
                [$bytes, $uploadId] = $this->size($video);
                $room->assertTakes($bytes, $uploadId);
                $run->update(['status' => 'fetching', 'tries' => $run->tries + 1, 'started_at' => $run->started_at ?? $clock->now(), 'cutting_at' => null, 'seconds' => null]);

                return new FetchFilmJob($run->id, $run->tries);
            }, 2);
        } catch (VideoProblem|UniqueConstraintViolationException) {
            // No room now, or another worker was faster: the film waits, and nobody goes before it.
            return null;
        }
    }

    /** @return array{int, string|null} the bytes of the film, and the upload it lies in while it is no original yet */
    private function size(HealthVideo $video): array
    {
        if ($video->source_file_id !== null) {
            return [StoredFile::query()->findOrFail($video->source_file_id)->size_bytes, null];
        }
        $upload = HealthVideoUpload::query()->where('video_id', $video->id)->where('status', 'complete')->first();

        return [$upload->size_bytes ?? 0, $upload?->id];
    }

    private function look(FilmFolder $folder, EndFilmRun $end, HealthVideoRun $run, SettingsService $settings, Clock $clock): ?CollectFilmJob
    {
        $length = $folder->sign('length', $run);
        if ($run->seconds === null && $length !== null && preg_match('/^[1-9]\d{0,5}$/D', $length) === 1) {
            $run->update(['seconds' => (int) $length]);
        }

        $word = $folder->sign('failed', $run);
        if ($word !== null) {
            $end->failed($run, self::reason($word));
        } elseif ($folder->sign('done', $run) !== null) {
            HealthVideoRun::query()->whereKey($run->id)->where('status', 'cutting')->where('tries', $run->tries)->update(['status' => 'checking']);

            return new CollectFilmJob($run->id, $run->tries);
        } elseif ($folder->sign('lost', $run) !== null
            || (! $folder->isStarted() && $this->isStill($run, $clock))
            || $clock->now()->greaterThan($run->cutting_at?->addSeconds($this->limit($run, $settings)))) {
            $end->lost($run);
        }

        return null;
    }

    /** The versions lie there and could not be stored: a worker was killed, or the store did not answer. */
    private function collectAgain(FilmFolder $folder, EndFilmRun $end, HealthVideoRun $run, SettingsService $settings, Clock $clock): ?CollectFilmJob
    {
        if (! $this->isStill($run, $clock)) {
            return null;
        }
        $until = $run->cutting_at?->addSeconds($this->limit($run, $settings))->addMinutes(self::RESULTS_WAIT_MINUTES);
        if ($folder->sign('done', $run) === null || $clock->now()->greaterThan($until)) {
            return $this->lost($end, $run);
        }
        $run->touch();

        return new CollectFilmJob($run->id, $run->tries);
    }

    private function lost(EndFilmRun $end, HealthVideoRun $run): null
    {
        $end->lost($run);

        return null;
    }

    private function isStill(HealthVideoRun $run, Clock $clock): bool
    {
        return $run->updated_at->lessThan($clock->now()->subMinutes(self::STILL_MINUTES));
    }

    /** Before the cutter named the length, the longest film counts. */
    private function limit(HealthVideoRun $run, SettingsService $settings): int
    {
        return self::CUT_SECONDS + self::CUT_TIMES * ($run->seconds ?? $settings->int('videos.max_minutes') * 60);
    }

    /** The cutter's words are matched, never stored: the two reasons that are ours to give are no words of the cutter. */
    private static function reason(string $word): FailCode
    {
        $code = FailCode::tryFrom($word);

        return $code === null || in_array($code, [FailCode::GivenUp, FailCode::CutterLost], true) ? FailCode::ResultRefused : $code;
    }
}
