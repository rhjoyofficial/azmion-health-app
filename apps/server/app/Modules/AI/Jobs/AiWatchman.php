<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Health\Checks\AiServiceCheck;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\AI\Client\AiService;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/**
 * Every minute: does the service answer? The web server cannot ask it, so the health check and the page of the office read the mark left
 * here. And tasks nobody touched for two minutes, because a worker was killed or the queue was lost, are taken up again. While the
 * queue still holds as many jobs as tasks are open nothing was lost, it is only slow, and a second job for each would make it slower.
 */
final class AiWatchman implements ShouldQueue
{
    use Queueable;

    private const int UNTOUCHED_MINUTES = 2;

    private const int A_RUN = 200;

    private const int MARK_SECONDS = 3600;

    public int $timeout = 55;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance->value);
    }

    public function handle(Clock $clock, AiService $service): void
    {
        if ($service->isThere()) {
            Cache::put(AiServiceCheck::ANSWERED_AT, $clock->now()->getTimestamp(), self::MARK_SECONDS);
        }
        $open = AiJob::query()->whereIn('status', ['queued', 'running']);
        $ids = (clone $open)->where('updated_at', '<', $clock->now()->subMinutes(self::UNTOUCHED_MINUTES))->orderBy('created_at')->limit(self::A_RUN)->pluck('kind', 'id');
        if ($ids->isEmpty() || Queue::size(QueueName::Ai->value) + Queue::size(QueueName::AiChat->value) >= $open->count()) {
            return;
        }
        AiJob::query()->whereKey($ids->keys())->whereIn('status', ['queued', 'running'])->update(['updated_at' => $clock->now()]);
        foreach ($ids as $id => $kind) {
            RunAiJob::dispatch($id, AiKind::tryFrom($kind)?->isTalk() ?? false);
        }
    }
}
