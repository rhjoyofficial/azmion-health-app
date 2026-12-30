<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Checks\CheckResult;
use App\Modules\Prescriptions\Support\Words\PatientWords;

/** A draft, checked and with its words: what the preview shows and what the signature signs. */
final readonly class Prepared
{
    /**
     * @param  array<string, string|null>  $answers  by Finding::key()
     * @param  list<'allergies'|'age'|'pregnancy'|'weight'>  $missingFacts
     */
    public function __construct(
        public CheckResult $result,
        public array $answers,
        public array $missingFacts,
        public PatientWords $patient,
        public string $patientBytes,
        public string $recordBytes,
        public string $wordsHash,
    ) {}
}
