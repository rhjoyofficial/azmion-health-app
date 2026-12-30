<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Jobs;

use App\Modules\DoctorPortal\Actions\Chats\GiveBackChat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every minute: a chat whose doctor went home without an answer waits for the next shift (plan-WP-19 decision 24). A second run does no harm. */
final class GiveBackChatsJob implements ShouldQueue
{
    use Queueable;

    public function handle(GiveBackChat $back): void
    {
        $back->ofEndedShifts();
    }
}
