<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\Calls\Support\TalkFacts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every minute: calls that are over and whose drafts nobody has begun (plan-WP-20 decision 15). A worker was lost, a piece of the recording
 * failed or never came. After a day nobody waits for them any more.
 */
final class DueDraftsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    private const int HOURS = 24;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance->value);
    }

    public function handle(TalkFacts $talks, Clock $clock): void
    {
        $kinds = array_map(static fn (AiKind $kind): string => $kind->value, AiKind::drafts());
        foreach ($talks->endedSince($clock->now()->subHours(self::HOURS))->chunk(self::AT_ONCE) as $some) {
            $ids = array_values($some->all());
            $begun = AiJob::query()->whereIn('consult_id', $ids)->whereIn('kind', $kinds)->whereNotIn('status', ['unavailable'])
                ->groupBy('consult_id')->havingRaw('count(DISTINCT kind) = ?', [count($kinds)])->pluck('consult_id')->all();
            foreach (array_diff($ids, $begun) as $consultId) {
                WriteDraftsJob::dispatch($consultId);
            }
        }
    }
}
