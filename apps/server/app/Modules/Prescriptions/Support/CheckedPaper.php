<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/**
 * What everybody who holds a paper may know of it (plan-WP-17 decision 33): no name, no initials, no age, no illness and no medicine, only
 * how many there are. So none of them can slip into the page.
 */
final readonly class CheckedPaper
{
    public function __construct(
        public PaperState $state,
        public int $version = 0,
        public string $doctorNameBn = '',
        public string $doctorNameEn = '',
        public string $bmdcNumber = '',
        /** "2027-01-15" in Dhaka, as the paper says. */
        public string $writtenOn = '',
        public string $today = '',
        /** Null: nobody can know how long it runs. */
        public ?bool $isCourseOver = null,
        public int $medicines = 0,
        /** The day it was replaced or cancelled. */
        public ?string $endedOn = null,
        /** A paper of the first weeks may have no number of six digits. */
        public bool $hasNumber = false,
    ) {}
}
