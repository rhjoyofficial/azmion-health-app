<?php

declare(strict_types=1);

namespace App\Core\Files\Jobs;

use App\Core\Files\Scan\FileScans;
use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Has one file scanned at once, so that a person waits seconds. When it gets lost, ScanWaitingFilesJob finds the file. */
final class ScanFileJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = FileScans::MOST_SECONDS;

    public function __construct(public readonly string $fileId)
    {
        $this->onQueue(QueueName::Scans->value);
    }

    public function handle(FileScans $scans): void
    {
        $scans->look($this->fileId);
    }
}
