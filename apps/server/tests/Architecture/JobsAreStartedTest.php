<?php

declare(strict_types=1);

use App\Core\Notify\DeliverNotification;
use App\Modules\Education\Jobs\CollectFilmJob;
use App\Modules\Education\Jobs\FetchFilmJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Tests\Architecture\Support\JobStartScan;
use Tests\Architecture\Support\SourceScan;
use Tests\TestCase;

pest()->extend(TestCase::class);

/*
 * A job that nobody starts does nothing, and nothing fails: its own tests run it by hand. On 26 Dec 2026 the job that ends the years
 * of a health record stood in no schedule that way.
 */

/**
 * Queued classes nobody starts in our source, each with its reason. A listener that is queued belongs here: its event starts it.
 *
 * @return array<class-string, string>
 */
function jobsStartedElsewhere(): array
{
    return [
        FetchFilmJob::class => 'StartFilmRunsJob keeps the next job in a variable until the folder of the films is free again',
        CollectFilmJob::class => 'the same',
        DeliverNotification::class => 'an empty shell for one release, for the jobs that still stand on the queue (plan-WP-15); WP-16 takes it away',
    ];
}

/** @return list<class-string> every class under app/ that runs on the queue */
function jobsOfTheApp(): array
{
    $app = str_replace('\\', '/', dirname(__DIR__, 2)).'/app/';
    $jobs = [];
    foreach (SourceScan::serverFiles(['app'], []) as $file) {
        $class = 'App\\'.str_replace('/', '\\', substr(str_replace('\\', '/', $file), strlen($app), -4));
        if (class_exists($class) && is_subclass_of($class, ShouldQueue::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $jobs[] = $class;
        }
    }

    return $jobs;
}

test('the scan names every planted job that is started, and none that is forgotten', function (): void {
    $fixture = dirname(__DIR__).'/Fixtures/Architecture/JobStarts.php';
    preg_match_all('#^final class (\w+) .*// (STARTED|FORGOTTEN)#m', (string) file_get_contents($fixture), $marks, PREG_SET_ORDER);
    $planted = array_map(fn (array $mark): string => 'Tests\\Fixtures\\Architecture\\'.$mark[1], array_filter($marks, fn (array $mark): bool => $mark[2] === 'STARTED'));
    sort($planted);

    expect($marks)->toHaveCount(15)
        ->and($planted)->toHaveCount(9)
        ->and(JobStartScan::started([$fixture]))->toBe($planted);
});

test('every queued class is in the schedule or dispatched somewhere under app/', function (): void {
    $jobs = jobsOfTheApp();
    $scheduled = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->description)->all();
    $started = [...$scheduled, ...JobStartScan::started(SourceScan::serverFiles(['app'], []))];

    expect(count($jobs))->toBeGreaterThan(30)
        ->and(array_values(array_diff($jobs, $started, array_keys(jobsStartedElsewhere()))))->toBe([], 'queued classes that nobody starts')
        // An exception that is not needed any more goes from the list.
        ->and(array_values(array_diff(array_keys(jobsStartedElsewhere()), array_diff($jobs, $started))))->toBe([]);
});
