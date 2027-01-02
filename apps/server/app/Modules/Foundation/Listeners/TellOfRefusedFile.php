<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Listeners;

use App\Core\Files\Events\FileScanned;
use App\Modules\Foundation\Jobs\TellOfRefusedFileJob;

/** A file that will never be handed out: its sender and the admins hear of it, by a job. */
final class TellOfRefusedFile
{
    public function handle(FileScanned $event): void
    {
        if ($event->state->isStopped()) {
            TellOfRefusedFileJob::dispatch($event->fileId);
        }
    }
}
