<?php

declare(strict_types=1);

namespace App\Modules\Accounts\DataRights;

use App\Core\DataRights\HealthRecord\HealthRecordEnding;
use App\Core\DataRights\HealthRecord\HealthRecordPart;

/** Allergies and illnesses of the profile. */
final readonly class ProfileRecord implements HealthRecordPart
{
    public function order(): int
    {
        return 60;
    }

    public function rows(): array
    {
        return ['person_allergies allergies WHERE allergies.person_id = persons.id', 'person_conditions conditions WHERE conditions.person_id = persons.id'];
    }

    public function end(HealthRecordEnding $ending): void
    {
        $ending->delete('person_allergies', 'person_id = ?');
        $ending->delete('person_conditions', 'person_id = ?');
    }
}
