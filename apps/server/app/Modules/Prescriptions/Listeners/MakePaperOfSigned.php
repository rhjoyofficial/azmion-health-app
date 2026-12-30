<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Listeners;

use App\Modules\Prescriptions\Events\PrescriptionReplaced;
use App\Modules\Prescriptions\Events\PrescriptionSigned;
use App\Modules\Prescriptions\Jobs\MakePapersJob;

/** A version was signed, the first one or a change: its paper is made now, not at the next round. */
final class MakePaperOfSigned
{
    public function handle(PrescriptionSigned|PrescriptionReplaced $event): void
    {
        MakePapersJob::dispatch($event->versionId);
    }
}
