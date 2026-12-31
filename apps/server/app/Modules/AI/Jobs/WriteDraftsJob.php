<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\AI\Actions\Drafts\StartDrafts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A piece was heard, or the recording is finished: are the drafts due? It carries the id alone. */
final class WriteDraftsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 55;

    public function __construct(public readonly string $consultId)
    {
        $this->onQueue(QueueName::Ai->value);
    }

    public function handle(StartDrafts $start): void
    {
        $start->handle($this->consultId);
    }
}
