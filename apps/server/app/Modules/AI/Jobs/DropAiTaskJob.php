<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\AI\Client\AiService;
use App\Modules\AI\Client\ServiceTrouble;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Somebody said no while the AI worked: the service stops and forgets it. Tried three times; after ten minutes it forgets by itself. */
final class DropAiTaskJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * A service that was just started listens again after six seconds.
     *
     * @var list<int>
     */
    public array $backoff = [8, 20];

    public int $timeout = 30;

    public function __construct(public readonly string $aiJobId)
    {
        $this->onQueue(QueueName::Ai->value);
    }

    /** @throws ServiceTrouble */
    public function handle(AiService $service): void
    {
        $service->drop($this->aiJobId);
    }
}
