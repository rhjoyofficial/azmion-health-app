<?php

declare(strict_types=1);

namespace App\Modules\Accounts\DataRights;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;

/** What the profile says about the health, and requests about the data. A request nobody has finished keeps the record. */
final class AccountUses implements UsesHealthRecord
{
    public function uses(): array
    {
        return [
            ['person_allergies allergies WHERE allergies.person_id = persons.id', 'allergies.created_at'],
            ['person_conditions conditions WHERE conditions.person_id = persons.id', 'conditions.created_at'],
            ["data_rights_requests asked WHERE asked.person_id = persons.id AND asked.type <> 'deletion'", 'asked.created_at'],
        ];
    }

    public function open(): array
    {
        return ['data_rights_requests asked WHERE asked.person_id = persons.id AND asked.closed_at IS NULL'];
    }
}
