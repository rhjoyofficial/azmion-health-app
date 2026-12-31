<?php

declare(strict_types=1);

namespace App\Modules\Support\DataRights;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;

/** Complaints and talks with support. An open complaint, talk or task keeps the record. */
final class SupportUses implements UsesHealthRecord
{
    public function uses(): array
    {
        return [
            ['complaints said WHERE said.person_id = persons.id', 'said.created_at'],
            ["support_messages words JOIN support_threads talk ON talk.id = words.thread_id WHERE talk.person_id = persons.id AND words.sender_side = 'user'", 'words.sent_at'],
            ['reviews rated JOIN consults visit ON visit.id = rated.consult_id WHERE visit.person_id = persons.id', 'rated.created_at'],
        ];
    }

    public function open(): array
    {
        return [
            "complaints said WHERE said.person_id = persons.id AND said.status <> 'closed'",
            "support_threads talk WHERE talk.person_id = persons.id AND talk.status <> 'closed'",
            "support_tasks task WHERE task.person_id = persons.id AND task.status IN ('open', 'in_progress')",
            "incidents event WHERE (event.person_id = persons.id OR event.consult_id IN (SELECT visit.id FROM consults visit WHERE visit.person_id = persons.id)) AND event.status <> 'closed'",
        ];
    }
}
