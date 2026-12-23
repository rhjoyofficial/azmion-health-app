<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;

/**
 * Deletes the files an erasure handed over (plan-WP-08 decision 33), at most 100 a job, and writes their log rows.
 * Nothing queues it yet, and it refuses until part F2 fills it.
 */
final class DeleteErasedFilesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  list<string>  $fileIds
     * @param  string  $requestId  the deletion request (`rule_value` of the log rows)
     * @param  string  $jobRunId  the run of EraseAccount or EraseDependant the rows belong to
     */
    public function __construct(public readonly array $fileIds, public readonly string $requestId, public readonly string $jobRunId)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(): void
    {
        throw new LogicException('DeleteErasedFilesJob is not built yet (plan-WP-08 group F, part F2)');
    }
}
