<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Accounts\Support\PersonFacts;

/** What a partner sees of a person, for an order that was sent to it: name, age and sex (plan-WP-22 decision 11). The caller writes the access log. */
final class PatientOfOrder
{
    public function __construct(private readonly PersonFacts $facts, private readonly BirthDate $births) {}

    /** @return array{name: string|null, age: int|null, sex: string|null} */
    public function of(string $personId): array
    {
        $person = $this->facts->forCall($personId);

        return ['name' => $person?->name, 'age' => $person?->birthDate === null ? null : $this->births->age($person->birthDate), 'sex' => $person?->sex];
    }
}
