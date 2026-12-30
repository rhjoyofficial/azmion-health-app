<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support\Words;

/**
 * The patient's part of a signed prescription (plan-WP-17 decision 20): all that paper, page, QR page and phone may show. It has no
 * place for the three facts, the warnings or a reason, so none of them can slip in.
 */
final readonly class PatientWords
{
    /**
     * @param  string  $date  of the signature in Dhaka, "2027-01-15"
     * @param  string  $label  first_visit or follow_up
     * @param  string  $age  as printed: "34" years, or "8 months"
     * @param  string|null  $weightKg  of a child, "12.5"
     * @param  list<WordsLine>  $lines
     * @param  list<array{name: string, note: string|null}>  $tests
     * @param  string|null  $followUpOn  "2027-02-15"
     */
    public function __construct(
        public string $number,
        public int $version,
        public string $date,
        public string $label,
        public string $patientName,
        public string $age,
        public string $sex,
        public ?string $weightKg,
        public string $doctorNameBn,
        public string $doctorNameEn,
        public string $doctorDegrees,
        public string $bmdcNumber,
        public string $diagnosis,
        public array $lines,
        public array $tests,
        public ?string $adviceBn,
        public ?string $adviceEn,
        public ?string $followUpOn,
    ) {}
}
