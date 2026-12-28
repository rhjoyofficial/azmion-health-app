<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Contracts\NotArrived;
use App\Core\Notify\Models\MessageLog;
use App\Core\Time\Clock;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Who hears that a message which must arrive did not (plan-WP-15 decision 7). The job of every minute finds the rows, after the
 * commit that ended them, so a worker that died and a web request that broke lose nothing. Rows about a thing that nobody
 * answers for stay as they are until somebody does (15b opens a task for them).
 */
final class FollowUps
{
    private const int AT_ONCE = 200;

    /** @var array<string, Closure(): NotArrived> */
    private array $things = [];

    public function __construct(private readonly Clock $clock) {}

    /** @param  Closure(): NotArrived  $answer */
    public function about(string $type, Closure $answer): void
    {
        $this->things[$type] = $answer;
    }

    public function run(): void
    {
        $ids = MessageLog::query()->needsFollowUp()->whereIn('about_type', array_keys($this->things))
            ->orderBy('created_at')->limit(self::AT_ONCE)->pluck('id');
        foreach ($ids as $id) {
            // One that breaks is reported and waits for the next minute; it keeps no other from being heard of.
            rescue(fn () => DB::transaction(fn () => $this->follow((string) $id), 3));
        }
    }

    private function follow(string $id): void
    {
        $row = MessageLog::query()->needsFollowUp()->whereKey($id)->lockForUpdate()->first();
        $about = $row?->about();
        if ($row === null || $about === null) {
            return;
        }
        $isTold = MessageLog::query()->where('about_type', $about->type)->where('about_id', $about->id)
            ->where('template_key', $row->template_key)->whereNotNull('followed_up_at')->exists();
        $row->followed_up_at = $this->clock->now();
        $row->updated_at = $this->clock->now();
        $row->saveExactly();
        if (! $isTold) {
            $this->things[$about->type]()->follow($row);
        }
    }
}
