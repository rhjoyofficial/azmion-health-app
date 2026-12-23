<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\Erasure\DeletionLocks;
use App\Modules\Accounts\Support\Erasure\DeletionStops;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Every day at 10:00 Dhaka (plan-WP-08 decision 51, "Stopped"): is the reason of each stopped deletion gone. The schedule
 * makes one without an id, which only queues one job a request; so many stopped ones never fill the time of one worker, one
 * that cannot be read holds up no other, and a queue that is hours behind skips no day (review W8F2, L1).
 */
final class LookAgainAtStoppedDeletionsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly ?string $requestId = null)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(DeletionLocks $locks, DeletionStops $stops): void
    {
        if ($this->requestId === null) {
            $stopped = DataRightsRequest::query()->where('type', 'deletion')->where('status', 'switched_off')->whereNotNull('stopped_at');
            foreach ($stopped->orderBy('stopped_at')->orderBy('id')->pluck('id') as $id) {
                self::dispatch((string) $id);
            }

            return;
        }
        $locks->transaction(function () use ($locks, $stops): void {
            $request = $locks->take((string) $this->requestId);
            if ($request !== null) {
                $stops->lookAgain($request);
            }
        });
    }
}
