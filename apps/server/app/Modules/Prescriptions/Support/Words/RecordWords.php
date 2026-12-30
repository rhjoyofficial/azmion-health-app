<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support\Words;

/**
 * The record part (plan-WP-17 decision 20): what the doctor asked and what the checker said. Only the doctor of the consult reads it,
 * and with a written reason the supervisor and the medical lead: no paper, no page, no phone, no other program.
 */
final readonly class RecordWords
{
    /**
     * @param  array<string, mixed>  $facts  allergies, pregnancy, weight, age: as asked today
     * @param  array<string, mixed>  $answers  what a rule made the doctor answer ("seen in person?")
     * @param  list<array{code: string, kind: string, severity: string, line: int|null, text: string, reason: string|null}>  $warnings
     * @param  array{rule_set: string, medicine_list: string, pairs: int}  $checkedAgainst
     */
    public function __construct(
        public string $number,
        public int $version,
        public array $facts,
        public array $answers,
        public array $warnings,
        public array $checkedAgainst,
    ) {}
}
