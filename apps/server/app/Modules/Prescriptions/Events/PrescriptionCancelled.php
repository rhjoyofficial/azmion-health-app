<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A signed prescription was cancelled. Sent after the commit, ids only. */
final readonly class PrescriptionCancelled
{
    use Dispatchable;

    public function __construct(public string $prescriptionId, public string $versionId) {}
}
