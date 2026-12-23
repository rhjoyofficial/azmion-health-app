<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Accounts\Actions\DataRights\RunDeletion;
use App\Modules\Accounts\Support\Erasure\DeletionLocks;
use App\Modules\Accounts\Support\Erasure\DeletionStops;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The erasure of one person whose date has passed (plan-WP-08 decision 51): calls RunDeletion, which asks everything again.
 * RunDueDeletionsJob queues it, one job a request, 3 tries.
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

    public function handle(RunDeletion $run): void
    {
        $run->handle($this->requestId);
    }

    /** The third try ended with an error: the request says so, and staff are told. The run of 10:00 tries it again. */
    public function failed(?Throwable $why): void
    {
        $locks = app(DeletionLocks::class);
        $locks->transaction(function () use ($locks): void {
            $request = $locks->take($this->requestId);
            if ($request !== null && $request->stopped_at === null) {
                app(DeletionStops::class)->stop($request, DeletionStops::FAILED);
            }
        });
    }
}
