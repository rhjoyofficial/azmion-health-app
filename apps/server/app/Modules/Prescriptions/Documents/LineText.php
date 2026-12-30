<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Documents;

use App\Modules\Prescriptions\Support\DosePlan;
use App\Modules\Prescriptions\Support\DoseWords;
use App\Modules\Prescriptions\Support\Words\WordsLine;

/** One medicine as the paper writes it. The page that checks a paper writes the same, so that the two can be compared word by word. */
final readonly class LineText
{
    public function __construct(private DosePlan $plan) {}

    /** "AMOXICILLIN 500 mg + CLAVULANIC ACID 125 mg" */
    public function contents(WordsLine $line): string
    {
        return implode(' + ', array_map(static fn (array $one): string => trim(mb_strtoupper($one['name']).' '.($one['strength'] ?? '')), $line->contents));
    }

    public function name(WordsLine $line): string
    {
        return trim(mb_strtoupper($line->name).' '.($line->strength ?? ''));
    }

    /** What the pharmacy sells for the whole course, "8 tablets"; null: it cannot be counted. */
    public function toSell(WordsLine $line, string $locale): ?string
    {
        $pieces = $this->plan->piecesToSell($line->dose);

        return $pieces === null ? null : (new DoseWords($locale))->amount($pieces * 10, $line->dose->unit);
    }
}
