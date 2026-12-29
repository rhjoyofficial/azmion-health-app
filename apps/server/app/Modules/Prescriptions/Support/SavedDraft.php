<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Calls\Support\ConsultState;
use App\Modules\Prescriptions\Checks\CheckResult;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;

/** A draft with what the checker says about it now, and the answers that stand. */
final readonly class SavedDraft
{
    /** @param  array<string, string|null>  $answers  by Finding::key() */
    public function __construct(public Prescription $prescription, public PrescriptionVersion $version, public ConsultState $consult, public CheckResult $result, public array $answers) {}
}
