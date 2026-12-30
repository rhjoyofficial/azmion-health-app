<?php

declare(strict_types=1);

namespace App\Modules\Booking\Console;

use App\Modules\Booking\Actions\Queue\RunQueue;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Models\QueueEntry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;

/**
 * The way back of WP-12b: everybody who waits is told and gets the whole fee back. Whoever has a doctor keeps that doctor. It does not
 * close the door: end or unpublish the running shift first, or the next patient joins behind it.
 */
#[Signature('queue:close {--force : do not ask first}')]
#[Description('End the wait of everybody in the line of "a doctor now"; each is told and gets the whole fee back')]
final class QueueCloseCommand extends Command
{
    use ConfirmableTrait;

    private const string STILL_OPEN = 'New patients can still join until the shift ends.';

    public function handle(RunQueue $queue): int
    {
        $waiting = fn (): int => QueueEntry::query()->whereIn('status', QueueStatus::IN_LINE)->count();
        if (! $this->confirmToProceed("{$waiting()} people wait for a doctor and get their fee back. ".self::STILL_OPEN, true)) {
            return self::FAILURE;
        }
        $ended = 0;
        // One look takes a part of a long line; a look that ends nobody means that the rest cannot be ended.
        while (($now = $queue->endAll()) > 0) {
            $ended += $now;
        }
        $this->info("Ended: {$ended}.");
        $this->warn(self::STILL_OPEN);
        $left = $waiting();
        if ($left > 0) {
            $this->error("Still in the line: {$left}. The log says why.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
