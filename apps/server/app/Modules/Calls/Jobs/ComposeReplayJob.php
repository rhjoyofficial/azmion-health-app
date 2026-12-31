<?php

declare(strict_types=1);

namespace App\Modules\Calls\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Calls\Actions\Watching\ComposeFilm;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Makes the copy for watching, one person's film a run (ComposeFilm). Not tried again by itself: ClearReplaysJob finds what was left. */
final class ComposeReplayJob implements ShouldQueue
{
    use Queueable;

    private const int AGAIN_SECONDS = 5;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public readonly string $copyId)
    {
        $this->onQueue(QueueName::Recordings);
    }

    public function handle(ComposeFilm $compose): void
    {
        match ($compose->handle($this->copyId)) {
            'more' => self::dispatch($this->copyId),
            'busy' => self::dispatch($this->copyId)->delay(self::AGAIN_SECONDS),
            'done' => null,
        };
    }
}
