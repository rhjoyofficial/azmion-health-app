<?php

declare(strict_types=1);

use App\Modules\Education\Jobs\EndOldUploadsJob;
use App\Modules\Education\Jobs\RemoveShownFilmsJob;
use App\Modules\Education\Jobs\StartFilmRunsJob;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/*
 * What the scheduler does for the health videos (plan-WP-23 decisions 2, 7 and 31). Nobody presses a button for these: without its
 * line in routes/console.php no film ever reaches the cutter, and an upload nobody finishes keeps its pieces.
 */

it('runs each job of the videos by the clock, never two at once', function (string $job, string $times): void {
    $events = collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => $event->description === $job)->values();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe($times)
        ->and($events[0]->withoutOverlapping)->toBeTrue();
})->with([
    'the next film goes to the cutter' => [StartFilmRunsJob::class, '* * * * *'],
    'uploads whose time is over end' => [EndOldUploadsJob::class, '35 * * * *'],
    'films with a person who may not be shown' => [RemoveShownFilmsJob::class, '20 * * * *'],
]);
