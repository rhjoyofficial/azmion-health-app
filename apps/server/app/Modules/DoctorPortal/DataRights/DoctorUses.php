<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\DataRights;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;

/** Notes and answers of a doctor. A chat nobody has answered keeps the record. */
final class DoctorUses implements UsesHealthRecord
{
    public function uses(): array
    {
        return [
            ['consult_notes notes JOIN consults noted ON noted.id = notes.consult_id WHERE noted.person_id = persons.id', 'greatest(notes.created_at, notes.signed_at)'],
            ['doctor_chat_messages words JOIN doctor_chats chat ON chat.id = words.chat_id WHERE chat.person_id = persons.id', 'words.sent_at'],
        ];
    }

    public function open(): array
    {
        return ["doctor_chats waits WHERE waits.person_id = persons.id AND waits.status IN ('awaiting_payment', 'waiting', 'assigned')"];
    }
}
