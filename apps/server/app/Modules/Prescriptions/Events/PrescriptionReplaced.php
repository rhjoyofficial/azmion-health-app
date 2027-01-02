<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A change was signed: the old version is no longer valid. Sent after the commit, ids only (WP-22 tells the pharmacy). */
final readonly class PrescriptionReplaced
{
    use Dispatchable;

    public function __construct(public string $prescriptionId, public string $oldVersionId, public string $versionId) {}
}
