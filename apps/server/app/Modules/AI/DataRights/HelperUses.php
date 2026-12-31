<?php

declare(strict_types=1);

namespace App\Modules\AI\DataRights;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;

/** A chat with the helper. While it is here its messages may point at a prescription or a chat with a doctor, so it goes first, by its own rule. */
final class HelperUses implements UsesHealthRecord
{
    public function uses(): array
    {
        return [['ai_chat_sessions talks WHERE talks.person_id = persons.id', 'talks.last_message_at']];
    }

    public function open(): array
    {
        return ['ai_chat_sessions talks WHERE talks.person_id = persons.id'];
    }
}
