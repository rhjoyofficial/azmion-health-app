<?php

declare(strict_types=1);

namespace App\Modules\Services\Listeners;

use App\Modules\Prescriptions\Events\PrescriptionCancelled;
use App\Modules\Prescriptions\Events\PrescriptionReplaced;
use App\Modules\Services\Jobs\StopOrdersOfEndedPapersJob;

/** A paper has ended: its orders stop. In a job of its own, so that a doctor who signs never waits for it and nothing there fails the signature. */
final class HearOfEndedPaper
{
    public function handle(PrescriptionReplaced|PrescriptionCancelled $event): void
    {
        StopOrdersOfEndedPapersJob::dispatch($event instanceof PrescriptionReplaced ? $event->oldVersionId : $event->versionId);
    }
}
