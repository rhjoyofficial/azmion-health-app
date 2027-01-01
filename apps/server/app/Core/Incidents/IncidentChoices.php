<?php

declare(strict_types=1);

namespace App\Core\Incidents;

/** What whoever hands a complaint over as an incident chooses from. Admin has the lists, Support asks; the two modules do not know each other. */
interface IncidentChoices
{
    /** @return list<string> */
    public function kinds(): array;

    /** @return list<string> */
    public function severities(): array;

    public function wordsMin(): int;
}
