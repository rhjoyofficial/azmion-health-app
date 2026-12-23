<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;

/**
 * The erasure of one person whose date has passed (plan-WP-08 decision 51): calls RunDeletion.
 * One job a request, 3 tries. Nothing queues it yet, and it refuses until part F2 fills it.
 */
final class EraseDuePersonJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Seconds the uniqueness lasts when a worker died with the job: shorter than the hour between two runs. */
    public int $uniqueFor = 3000;

    public function __construct(public readonly string $requestId)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function uniqueId(): string
    {
        return $this->requestId;
    }

    public function handle(): void
    {
        throw new LogicException('EraseDuePersonJob is not built yet (plan-WP-08 group F, part F2)');
    }
}
