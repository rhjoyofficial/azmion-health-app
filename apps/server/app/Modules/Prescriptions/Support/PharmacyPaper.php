<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/** One signed version for an order at a pharmacy (plan-WP-22 decisions 5 and 11). It has no place for the diagnosis, a test, an advice or a note. */
final readonly class PharmacyPaper
{
    /**
     * @param  bool  $isValid  signed, the newest one, and not cancelled
     * @param  string  $date  of the signature in Dhaka, "2027-01-15"
     * @param  list<PharmacyLine>  $lines
     */
    public function __construct(
        public string $prescriptionId,
        public string $versionId,
        public string $personId,
        public bool $isValid,
        public string $date,
        public string $doctorNameBn,
        public string $doctorNameEn,
        public string $bmdcNumber,
        public array $lines,
    ) {}
}
