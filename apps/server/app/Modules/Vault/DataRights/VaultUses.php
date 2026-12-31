<?php

declare(strict_types=1);

namespace App\Modules\Vault\DataRights;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;

/** An upload that was never saved, and what a doctor did about an alert. An open alert keeps the record. */
final class VaultUses implements UsesHealthRecord
{
    public function uses(): array
    {
        return [
            ['upload_sessions uploads WHERE uploads.person_id = persons.id', 'uploads.created_at'],
            ['critical_alerts alerts JOIN observations value ON value.id = alerts.observation_id WHERE value.person_id = persons.id', 'greatest(alerts.acknowledged_at, alerts.outcome_at)'],
        ];
    }

    public function open(): array
    {
        return ["critical_alerts alerts JOIN observations value ON value.id = alerts.observation_id WHERE value.person_id = persons.id AND (alerts.outcome IS NULL OR alerts.outcome = 'not_reached')"];
    }
}
