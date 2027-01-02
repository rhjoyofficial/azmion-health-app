<?php

declare(strict_types=1);

namespace App\Modules\Calls\DataRights;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;

/** The call itself, what was written in it, and a look at its recording. A call that runs or still waits for its result keeps the record. */
final class CallUses implements UsesHealthRecord
{
    public function uses(): array
    {
        return [
            ['consults held WHERE held.person_id = persons.id', 'held.ended_at'],
            ['call_messages words JOIN consults talk ON talk.id = words.consult_id WHERE talk.person_id = persons.id', 'words.sent_at'],
            ["recording_access_logs views JOIN recordings film ON film.id = views.recording_id JOIN consults filmed ON filmed.id = film.consult_id
                WHERE filmed.person_id = persons.id AND views.role NOT IN ('ADM', 'ML', 'FIN', 'OPS', 'CE', 'APR', 'PU')", 'views.started_at'],
        ];
    }

    public function open(): array
    {
        return ["consults runs WHERE runs.person_id = persons.id AND (runs.status IN ('in_progress', 'interrupted') OR (runs.ended_at IS NOT NULL AND runs.service_outcome IS NULL))"];
    }
}
