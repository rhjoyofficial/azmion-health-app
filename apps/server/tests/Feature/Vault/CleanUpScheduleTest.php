<?php

declare(strict_types=1);

use App\Modules\Vault\Jobs\ExpireUploadSessionsJob;
use App\Modules\Vault\Jobs\PurgeDeletedVaultFilesJob;
use App\Modules\Vault\Jobs\SweepVaultFilesJob;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;

/*
 * plan-WP-18 decisions 9 and 19: the three clean-up jobs run every hour, and once a week the sweep looks at every file.
 */

/** @return array<string, Event> the lines of the schedule for this job, by their time */
function cusEvents(string $job): array
{
    return collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => $event->description === $job)->keyBy('expression')->all();
}

it('runs every hour, never two of one at a time', function (string $job): void {
    $hourly = collect(cusEvents($job))->filter(fn (Event $event): bool => preg_match('/^\d+ \* \* \* \*$/', $event->expression) === 1);

    expect($hourly)->toHaveCount(1)->and($hourly->first()?->withoutOverlapping)->toBeTrue();
})->with([ExpireUploadSessionsJob::class, PurgeDeletedVaultFilesJob::class, SweepVaultFilesJob::class]);

it('looks at the files of a week every hour, and at all of them once a week', function (): void {
    Queue::fake();
    $full = [];
    foreach (cusEvents(SweepVaultFilesJob::class) as $time => $event) {
        $event->run(app());
        $full[str_ends_with($time, '* * * *') ? 'hourly' : 'weekly'] = Queue::pushed(SweepVaultFilesJob::class)->last()?->full;
        expect($event->withoutOverlapping)->toBeTrue();
    }

    expect($full)->toEqual(['hourly' => false, 'weekly' => true]);
});
