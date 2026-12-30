<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A doctor has answered a chat. WP-21, which has the page of the patient, tells them. Ids only. */
final readonly class DoctorChatAnswered implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $chatId, public string $personId) {}
}
