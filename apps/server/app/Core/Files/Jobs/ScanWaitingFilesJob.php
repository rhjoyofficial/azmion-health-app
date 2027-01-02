<?php

declare(strict_types=1);

namespace App\Core\Files\Jobs;

use App\Core\Files\Scan\FileScans;
use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every minute: is the scanner there (the health page reads the answer), and what waits, the longest first, in small steps. */
final class ScanWaitingFilesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** No new file is begun after this. */
    private const int SECONDS = 40;

    public int $tries = 1;

    /** One at a time: with a slow scanner a second one would take the worker of the file somebody waits for. */
    public int $uniqueFor = 240;

    public int $timeout = self::SECONDS + FileScans::MOST_SECONDS;

    public function __construct(public readonly int $batch = 200)
    {
        $this->onQueue(QueueName::Scans->value);
    }

    public function handle(FileScans $scans): void
    {
        $scans->lookAtWaiting($this->batch, self::SECONDS);
    }
}
