<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\AI\Actions\Brief\ThrowAwayOld;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The second try of ThrowAwayOld, when it could not be done at once. */
final class ThrowAwayOldJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 55;

    public function __construct(public readonly string $bookingId)
    {
        $this->onQueue(QueueName::Critical->value);
    }

    public function handle(ThrowAwayOld $old): void
    {
        $old->handle($this->bookingId);
    }
}
