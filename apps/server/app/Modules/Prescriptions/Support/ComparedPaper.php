<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/** What somebody sees who typed the six digits of the paper (plan-WP-17 decision 35): the medicines, the initials and the age group, nothing else. */
final readonly class ComparedPaper
{
    /**
     * @param  string  $initials  "র. খ."
     * @param  int|null  $ageFrom  30 for "30 to 39 years"; 0 for a child under 10; null: the paper names no age
     * @param  list<array{contents: string, name: string, route: string, how: string, toSell: string|null}>  $lines
     */
    public function __construct(public string $initials, public ?int $ageFrom, public array $lines) {}
}
