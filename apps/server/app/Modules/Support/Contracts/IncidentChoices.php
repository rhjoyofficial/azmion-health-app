<?php

declare(strict_types=1);

namespace App\Modules\Support\Contracts;

/** What whoever hands a complaint over as an incident chooses from. The lists belong to the incidents (Admin), which stand above this module. */
interface IncidentChoices
{
    /** @return list<string> */
    public function kinds(): array;

    /** @return list<string> */
    public function severities(): array;

    public function wordsMin(): int;
}
