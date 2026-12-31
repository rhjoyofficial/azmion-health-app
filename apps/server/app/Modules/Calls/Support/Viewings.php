<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Models\RecordingAccessLog;
use Illuminate\Contracts\Cache\Repository;

/**
 * Who is watching now (plan-WP-16 decision 35). The line in `recording_access_logs` stands before the first MB; its end is written when
 * the page is closed, or after five minutes in which nobody asked for a piece. The last moment stands in the cache alone: when that is
 * emptied, a viewing ends too early and the person presses "play" again.
 */
final class Viewings
{
    public const int SILENT_SECONDS = 300;

    public function __construct(private readonly Repository $cache, private readonly Clock $clock) {}

    /** The open line of this person for this recording. */
    public function open(User $user, string $recordingId): ?RecordingAccessLog
    {
        return RecordingAccessLog::query()->where('user_id', $user->id)->where('recording_id', $recordingId)->whereNull('ended_at')->latest('started_at')->first();
    }

    public function touch(RecordingAccessLog $viewing): void
    {
        $this->cache->put(self::key($viewing->id), $this->clock->now()->getTimestamp(), self::SILENT_SECONDS * 2);
    }

    public function end(RecordingAccessLog $viewing): void
    {
        $last = $this->cache->get(self::key($viewing->id));
        $at = is_int($last) ? $viewing->started_at->max($this->clock->now()->setTimestamp($last)) : $this->clock->now();
        RecordingAccessLog::query()->whereKey($viewing->id)->whereNull('ended_at')->update(['ended_at' => $at]);
        $this->cache->forget(self::key($viewing->id));
    }

    public function endSilent(): void
    {
        $limit = $this->clock->now()->subSeconds(self::SILENT_SECONDS);
        RecordingAccessLog::query()->whereNull('ended_at')->where('started_at', '<', $limit)->orderBy('started_at')->limit(500)->get()
            ->filter(fn (RecordingAccessLog $one): bool => (int) $this->cache->get(self::key($one->id), 0) < $limit->getTimestamp())
            ->each(fn (RecordingAccessLog $one) => $this->end($one));
    }

    private static function key(string $viewingId): string
    {
        return "calls.viewing.{$viewingId}";
    }
}
