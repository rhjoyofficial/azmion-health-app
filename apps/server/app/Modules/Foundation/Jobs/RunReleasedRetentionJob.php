<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Jobs;

use App\Core\DataRights\Retention\RetentionNight;
use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The deletion an admin released (ReleaseRetentionRun). RetentionNight asks the run again, so a second one finds nothing to do. */
final class RunReleasedRetentionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(public readonly string $runId)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(RetentionNight $night): void
    {
        $night->runReleased($this->runId);
    }
}
