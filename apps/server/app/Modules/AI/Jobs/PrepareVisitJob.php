<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\AI\Actions\Brief\PrepareVisit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Something about a visit has changed, or it is near: bring its brief up to date (plan-WP-20 decision 11). It carries the id alone. */
final class PrepareVisitJob implements ShouldQueue
{
    use Queueable;

    private const int LOOK_AGAIN_SECONDS = 15;

    /** With 15 seconds between them, longer than a brief may take. */
    public int $tries = 8;

    public int $timeout = 55;

    public function __construct(public readonly string $bookingId)
    {
        $this->onQueue(QueueName::Ai->value);
    }

    public function handle(PrepareVisit $prepare): void
    {
        if ($prepare->handle($this->bookingId) && $this->attempts() < $this->tries) {
            $this->release(self::LOOK_AGAIN_SECONDS);
        }
    }
}
