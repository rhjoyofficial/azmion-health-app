<?php

declare(strict_types=1);

namespace App\Modules\AI\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\AI\Actions\RunTask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One step of one task for the AI: send it, or ask how far it is. While it is under way the job goes back into the queue and no worker
 * waits (plan-WP-20 decision 3). It carries the id alone. The end is set by the time of the task (`ai.answer_seconds`), not by a number
 * of tries; what breaks three times by itself ends the task.
 */
final class RunAiJob implements ShouldQueue
{
    use Queueable;

    /** Seconds until the next question. */
    private const array PAUSES = [2, 4, 8, 15];

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 55;

    /** After it broke by itself. */
    public int $backoff = 5;

    public function __construct(public readonly string $aiJobId, bool $isTalk = false)
    {
        if ($isTalk) {
            $this->onQueue(QueueName::AiChat->value);
        } else {
            $this->onQueue(QueueName::Ai->value);
        }
    }

    public function handle(RunTask $run): void
    {
        if ($run->step($this->aiJobId)) {
            $this->release(self::PAUSES[min(max(1, $this->attempts()), count(self::PAUSES)) - 1]);
        }
    }

    public function failed(?Throwable $why): void
    {
        app(RunTask::class)->giveUp($this->aiJobId);
    }
}
