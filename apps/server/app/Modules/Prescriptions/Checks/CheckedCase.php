<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

use App\Modules\Prescriptions\Support\SafetyFacts;

/**
 * Everything the checks look at, read once (CaseReader). `running` holds only what the doctor may read: a medicine that the patient hides
 * is never in here, so no answer, number or line of the log can tell of it (plan-WP-17 decision 17).
 */
final readonly class CheckedCase
{
    /**
     * @param  list<CheckedLine>  $lines
     * @param  list<RuleRow>  $rules
     * @param  list<PairRow>  $pairs  the living ones that touch a content of these lines
     * @param  list<AllergyRow>  $allergies
     * @param  list<RunningLine>  $running
     * @param  array<string, string>  $priorDays  content id => the newest day it was signed before, "2027-01-15", only what the doctor may read
     * @param  array<string, int>  $askAbove  unit => the most at one time before the page asks "Really?"
     */
    public function __construct(
        public array $lines,
        public string $mode,
        public string $label,
        public int $videoSeconds,
        public int $videoSecondsNeeded,
        public string $today,
        public ?int $ageYears,
        public SafetyFacts $facts,
        public array $rules,
        public array $pairs,
        public array $allergies,
        public array $running,
        public array $priorDays,
        public array $askAbove,
        public bool $isPractice,
        public ?int $visitAfterDays,
    ) {}
}
