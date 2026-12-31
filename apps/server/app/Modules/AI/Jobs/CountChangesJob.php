<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\AI\Actions\Changes\CountChanges;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** After a consult was closed: what became of the proposals (plan-WP-20 decision 21). Ids only. Twice is the same as once. */
final class CountChangesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $consultId)
    {
        $this->onQueue(QueueName::Maintenance->value);
    }

    public function handle(CountChanges $count): void
    {
        $count->handle($this->consultId);
    }
}
