<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\DataRights;

use App\Core\DataRights\HealthRecord\HealthRecordEnding;
use App\Core\DataRights\HealthRecord\HealthRecordPart;

/** The notes of a consult and the chats with a doctor. */
final readonly class DoctorRecord implements HealthRecordPart
{
    public function order(): int
    {
        return 40;
    }

    public function rows(): array
    {
        return [
            'consult_notes notes JOIN consults noted ON noted.id = notes.consult_id WHERE noted.person_id = persons.id',
            'doctor_chats chat WHERE chat.person_id = persons.id',
        ];
    }

    public function end(HealthRecordEnding $ending): void
    {
        $ending->delete('consult_notes', 'consult_id IN (SELECT id FROM consults WHERE person_id = ?)');
        // The messages before their chat: their guard asks the chat whose they are.
        $ending->delete('doctor_chat_messages', 'chat_id IN (SELECT id FROM doctor_chats WHERE person_id = ?)', files: ['file_id']);
        $ending->delete('doctor_chats', 'person_id = ?');
    }
}
