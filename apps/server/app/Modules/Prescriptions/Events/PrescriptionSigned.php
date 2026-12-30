<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** The first version of a prescription was signed. Sent after the commit, ids only (WP-22 and the paper listen). */
final readonly class PrescriptionSigned
{
    use Dispatchable;

    public function __construct(public string $prescriptionId, public string $versionId) {}
}
