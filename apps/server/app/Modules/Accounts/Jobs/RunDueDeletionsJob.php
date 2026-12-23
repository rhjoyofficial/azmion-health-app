<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\DeletionDates;
use App\Modules\Accounts\Support\Erasure\DeletionLocks;
use App\Modules\Accounts\Support\Erasure\DeletionStops;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Every hour from 10:00 to 17:00 Dhaka (plan-WP-08 decision 51): queues the last notices and the erasures that are due, at
 * most 500 of each and the oldest date first. It only chooses: each job asks everything again under its locks, so a run
 * twice, late or not at all erases nobody too early. A stopped request is left out in the SELECT itself, so stopped ones
 * never fill the 500; the first run of the day looks at every one of them again before it queues.
 */
final class RunDueDeletionsJob implements ShouldQueue
{
    use Queueable;

    public const int AT_ONCE = 500;

    /** The hour in Dhaka in which stopped requests are looked at again: once a day. */
    private const int LOOK_AGAIN_AT = 10;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock, DeletionLocks $locks, DeletionStops $stops): void
    {
        $now = $clock->now();
        if (DhakaTime::toDhaka($now)->hour === self::LOOK_AGAIN_AT) {
            $this->lookAgain($locks, $stops);
        }
        foreach ($this->waiting()->whereNull('last_notice_at')->where('erase_after', '<=', self::time($now->addDays(DeletionDates::LAST_NOTICE_DAYS)))->pluck('id') as $id) {
            SendDeletionNoticeJob::dispatch((string) $id);
        }
        foreach ($this->waiting()->whereNotNull('last_notice_at')->where('erase_after', '<', self::time($now))->pluck('id') as $id) {
            EraseDuePersonJob::dispatch((string) $id);
        }
    }

    /** @return Builder<DataRightsRequest> */
    private function waiting(): Builder
    {
        return DataRightsRequest::query()->where('type', 'deletion')->where('status', 'switched_off')->whereNull('stopped_at')
            ->orderBy('erase_after')->orderBy('id')->limit(self::AT_ONCE);
    }

    /** One transaction each: a request that cannot be read today is reported and does not hold up the others. */
    private function lookAgain(DeletionLocks $locks, DeletionStops $stops): void
    {
        $stopped = DataRightsRequest::query()->where('type', 'deletion')->where('status', 'switched_off')->whereNotNull('stopped_at')->orderBy('id')->pluck('id');
        foreach ($stopped as $id) {
            try {
                $locks->transaction(function () use ($locks, $stops, $id): void {
                    $request = $locks->take((string) $id);
                    if ($request !== null) {
                        $stops->lookAgain($request);
                    }
                });
            } catch (Throwable $failed) {
                report($failed);
            }
        }
    }

    private static function time(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
