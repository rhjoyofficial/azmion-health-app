<?php

declare(strict_types=1);

namespace App\Modules\Calls\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Calls\Actions\Watching\ComposeFilm;
use App\Modules\Calls\Actions\Watching\DropCopies;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Support\Viewings;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every minute (plan-WP-16 decisions 31, 32 and 35): copies nobody played for so long go, one that a killed worker left half way is tried
 * once more, one that waits is sent again, and a viewing in which nobody asks for a piece any more gets its end.
 */
final class ClearReplaysJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Longer than ComposeReplayJob can live. */
    private const int LEFT_MINUTES = 15;

    private const int AT_ONCE = 200;

    public int $timeout = 300;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct()
    {
        $this->onQueue(QueueName::Recordings);
    }

    public function handle(DropCopies $drop, Viewings $viewings, Clock $clock): void
    {
        $viewings->endSilent();
        $now = $clock->now();
        RecordingReplay::query()->where('status', '<>', 'expired')->where('expires_at', '<=', $now)->orderBy('expires_at')->limit(self::AT_ONCE)->pluck('id')
            ->each(fn (string $id) => $drop->one($id, 'nobody has played this copy for its time'));

        $left = $now->subMinutes(self::LEFT_MINUTES);
        RecordingReplay::query()->where('status', 'composing')->where('updated_at', '<', $left)->where('tries', '>=', ComposeFilm::MAX_TRIES - 1)->update(['status' => 'failed', 'tries' => ComposeFilm::MAX_TRIES, 'updated_at' => $now]);
        RecordingReplay::query()->where('status', 'composing')->where('updated_at', '<', $left)->update(['status' => 'queued', 'tries' => 1, 'updated_at' => $now->subMinute()]);
        // Two jobs of one copy do no harm: one of them finds the room taken, or nothing left to do.
        RecordingReplay::query()->where('status', 'queued')->where('updated_at', '<=', $now->subMinute())->orderBy('created_at')->limit(5)->pluck('id')
            ->each(static fn (string $id) => ComposeReplayJob::dispatch($id));
    }
}
