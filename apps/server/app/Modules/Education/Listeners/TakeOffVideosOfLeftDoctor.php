<?php

declare(strict_types=1);

namespace App\Modules\Education\Listeners;

use App\Modules\Doctors\Events\DoctorStatusChanged;
use App\Modules\Education\Jobs\CleanVideoFilesJob;

/** CleanVideoFilesJob does the work on the queue, so the audit trail names the server and not whoever ended the work with the doctor. */
final class TakeOffVideosOfLeftDoctor
{
    public function handle(DoctorStatusChanged $event): void
    {
        if ($event->to === 'left') {
            CleanVideoFilesJob::dispatch('left')->afterCommit();
        }
    }
}
