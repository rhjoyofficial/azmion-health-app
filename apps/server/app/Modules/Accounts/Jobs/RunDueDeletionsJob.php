<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\DeletionDates;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every hour from 10:00 to 17:00 Dhaka (plan-WP-08 decision 51): queues the last notices and the erasures that are due, at
 * most 500 of each and the oldest date first. It only chooses: each job asks everything again under its locks, so a run
 * twice, late or not at all erases nobody too early. A stopped request is left out in the SELECT itself, so stopped ones
 * never fill the 500; LookAgainAtStoppedDeletionsJob looks at those once a day.
 */
final class RunDueDeletionsJob implements ShouldQueue
{
    use Queueable;

    public const int AT_ONCE = 500;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock): void
    {
        $now = $clock->now();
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

    private static function time(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
