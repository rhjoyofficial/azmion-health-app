<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Films;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Education\Actions\Upload\EndUpload;
use App\Modules\Education\Jobs\StartFilmRunsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Support\FailCode;
use App\Modules\Education\Support\KnownFilm;
use App\Modules\Education\Support\VideoNotices;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The only code that ends a run, whatever happened (plan-WP-23 decision 7): done, refused, lost, or staff gave up. It writes the end
 * into the rows; StartFilmRunsJob, sent after the commit and every minute, empties the folder and takes the next film.
 *
 * A worker names the run AND the try it works on. When staff gave up meanwhile, or another worker went on with the next try, the late
 * answer changes nothing and gets false. The lock order is always the video, then the run.
 */
final class EndFilmRun
{
    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly EndUpload $uploads,
    ) {}

    /**
     * The versions are there. $write puts them on the video and moves it on, in the same transaction.
     *
     * Not when staff marked this very film, here or in another video, also while it was being cut (decision 18): then the run failed,
     * nothing is written, and the answer is false.
     *
     * @param  Closure(HealthVideo): void  $write
     */
    public function done(HealthVideoRun $run, Closure $write): bool
    {
        return $this->onRun($run, function (HealthVideo $video, HealthVideoRun $run) use ($write): bool {
            if (KnownFilm::isClosedNow($video)) {
                $this->fail($video, $run, FailCode::FilmClosed);

                return false;
            }
            $write($video);
            $run->update(['status' => 'done', 'ended_at' => $this->clock->now()]);

            return true;
        });
    }

    /** The film itself is the reason, so another try would end the same way. */
    public function failed(HealthVideoRun $run, FailCode $code): bool
    {
        return $this->onRun($run, function (HealthVideo $video, HealthVideoRun $run) use ($code): bool {
            $this->fail($video, $run, $code);

            return true;
        });
    }

    /** The cutter or a worker went away in the middle. The film waits again; after the third time it failed. */
    public function lost(HealthVideoRun $run): bool
    {
        return $this->onRun($run, function (HealthVideo $video, HealthVideoRun $run): bool {
            if ($run->tries < HealthVideoRun::MAX_TRIES) {
                $run->update(['status' => 'waiting', 'cutting_at' => null, 'seconds' => null]);
            } else {
                $this->fail($video, $run, FailCode::CutterLost);
            }

            return true;
        });
    }

    /** Staff pressed "Give up". Both rows are locked by the caller, inside its transaction. */
    public function givenUp(HealthVideo $video, HealthVideoRun $run, User $staff): void
    {
        $this->fail($video, $run, FailCode::GivenUp, $staff);
        self::next();
    }

    /** @param  Closure(HealthVideo, HealthVideoRun): bool  $change  false: the run ended, but not the way its caller wanted */
    private function onRun(HealthVideoRun $run, Closure $change): bool
    {
        return DB::transaction(function () use ($run, $change): bool {
            $video = HealthVideo::query()->whereKey($run->video_id)->lockForUpdate()->first();
            $now = HealthVideoRun::query()->whereKey($run->id)->active()->where('tries', $run->tries)->lockForUpdate()->first();
            if ($video === null || $now === null) {
                return false;
            }
            $isAsWanted = $change($video, $now);
            self::next();

            return $isAsWanted;
        }, 2);
    }

    private function fail(HealthVideo $video, HealthVideoRun $run, FailCode $code, ?User $staff = null): void
    {
        $run->update(['status' => 'failed', 'fail_code' => $code->value, 'ended_at' => $this->clock->now(), 'ended_by' => $staff?->id]);
        // A film that never became an original comes again as a new upload; the old one must not stand in its way.
        $this->uploads->ofVideo($video->id);
        $video->update(['status' => 'failed', 'fail_code' => $code->value]);
        $this->audit->audit($staff === null ? 'video.film_failed' : 'video.film_given_up', $video, ['fail_code' => null], ['fail_code' => $code->value]);
        VideoNotices::toDoctor($video, VideoNotices::FAILED);
    }

    private static function next(): void
    {
        DB::afterCommit(static fn () => StartFilmRunsJob::dispatch());
    }
}
