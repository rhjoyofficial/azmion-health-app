<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\Words\PatientWords;

/** One signed version as the patient's side may read it. */
final readonly class ShownPrescription
{
    /**
     * @param  string|null  $firstDay  "I have the medicine", as somebody of the patient's side said it
     * @param  list<array{index: int, state: 'on'|'not_today'|'later'|'when_needed'|'over'|'visit_due', begins: string|null, last: string|null, next: string|null}>  $today
     * @param  list<PrescriptionVersion>  $versions  every signed one, the newest first
     */
    public function __construct(
        public Prescription $prescription,
        public PrescriptionVersion $version,
        public PersonBasis $basis,
        public PatientWords $words,
        public ?string $firstDay,
        public array $today,
        public array $versions,
    ) {}

    public function isNewest(): bool
    {
        return $this->versions[0]->id === $this->version->id;
    }
}
