<?php

declare(strict_types=1);

namespace App\Core\Notify\Console;

use App\Core\Notify\Contracts\ReminderRound;
use App\Core\Notify\PlannedReminders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The clock of every reminder (plan-WP-15 decisions 12 and 15). It tells nobody anything itself, it only hands out work. One round
 * that breaks is reported and keeps no other from its work.
 */
#[Signature('reminders:run')]
#[Description('Hand out the reminders that are due this minute')]
final class RunReminders extends Command
{
    public function handle(PlannedReminders $planned): int
    {
        foreach ($this->laravel->tagged(ReminderRound::TAG) as $round) {
            rescue(fn () => $round->handOut());
        }
        rescue(fn () => $planned->handOut());

        return self::SUCCESS;
    }
}
