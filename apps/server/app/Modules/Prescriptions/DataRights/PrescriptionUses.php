<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\DataRights;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;

/** What a doctor wrote, signed or cancelled, and what the patient did with it. */
final class PrescriptionUses implements UsesHealthRecord
{
    public function uses(): array
    {
        return [
            ['prescription_versions papers JOIN prescriptions paper ON paper.id = papers.prescription_id WHERE paper.person_id = persons.id', 'greatest(papers.created_at, papers.signed_at, papers.cancelled_at)'],
            ['prescription_starts begun JOIN prescription_versions taken ON taken.id = begun.version_id JOIN prescriptions paper ON paper.id = taken.prescription_id WHERE paper.person_id = persons.id', 'begun.created_at'],
            ['prescription_shares sent JOIN prescription_versions given ON given.id = sent.version_id JOIN prescriptions paper ON paper.id = given.prescription_id WHERE paper.person_id = persons.id', 'sent.shared_at'],
            ['medication_reminders alarms WHERE alarms.person_id = persons.id', 'alarms.created_at'],
        ];
    }

    public function open(): array
    {
        return [];
    }
}
