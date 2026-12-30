<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Contracts\CallsInstead;
use App\Core\Notify\Contracts\NotArrived;
use App\Core\Notify\Models\MessageLog;
use App\Core\Time\Clock;
use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Who hears that a message which must arrive did not (plan-WP-15 decision 7). The job of every minute finds the rows, after the
 * commit that ended them, so a worker that died and a web request that broke lose nothing. Rows about a thing that nobody
 * answers for stay as they are until somebody does.
 *
 * A thing has one of two answers: about() for what its own module does, call() where the office picks up the phone.
 */
final class FollowUps
{
    private const int AT_ONCE = 200;

    /** @var array<string, Closure(): NotArrived> */
    private array $things = [];

    /** @var array<string, Closure(): CallsInstead> */
    private array $calls = [];

    public function __construct(private readonly Clock $clock) {}

    /** @param  Closure(): NotArrived  $answer */
    public function about(string $type, Closure $answer): void
    {
        $this->things[$type] = $answer;
    }

    /** @param  Closure(): CallsInstead  $answer */
    public function call(string $type, Closure $answer): void
    {
        $this->calls[$type] = $answer;
    }

    public function run(): void
    {
        $this->tell();
        $this->callInstead();
    }

    private function tell(): void
    {
        $ids = MessageLog::query()->needsFollowUp()->whereIn('about_type', array_keys($this->things))
            ->orderBy('created_at')->limit(self::AT_ONCE)->pluck('id');
        foreach ($ids as $id) {
            // One that breaks is reported and waits for the next minute; it keeps no other from being heard of.
            rescue(fn () => DB::transaction(fn () => $this->follow((string) $id), 3));
        }
    }

    private function callInstead(): void
    {
        $rows = MessageLog::query()->needsFollowUp()->whereIn('about_type', array_keys($this->calls))->whereNotExists(self::mayStillArrive(...))
            ->orderBy('created_at')->limit(self::AT_ONCE)->get();
        foreach ($rows as $row) {
            rescue(fn () => DB::transaction(function () use ($row): void {
                $this->calls[(string) $row->about_type]()->call($row);
                $this->mark(MessageLog::query()->needsFollowUp()->whereKey($row->id)->lockForUpdate()->first());
            }, 3));
        }
    }

    /** Another message about the same thing that is on its way, or whose second try may still come. */
    private static function mayStillArrive(QueryBuilder $other): void
    {
        $other->selectRaw('1')->from('message_logs as other')->where('other.must_arrive', true)
            ->whereColumn('other.about_id', 'message_logs.about_id')->whereColumn('other.about_type', 'message_logs.about_type')
            ->where(fn (QueryBuilder $open) => $open->whereIn('other.status', ['queued', 'waiting', 'sending'])
                ->orWhere(fn (QueryBuilder $silent) => $silent->where('other.status', 'unknown')->whereNotNull('other.due_at')));
    }

    private function mark(?MessageLog $row): void
    {
        if ($row !== null) {
            $row->followed_up_at = $this->clock->now();
            $row->updated_at = $this->clock->now();
            $row->saveExactly();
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
        $this->mark($row);
        if (! $isTold) {
            $this->things[$about->type]()->follow($row);
        }
    }
}
