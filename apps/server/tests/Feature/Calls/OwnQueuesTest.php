<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\Calls\Jobs\DecideOverdueJob;
use App\Modules\Calls\Jobs\LookAtRoomJob;
use App\Modules\Calls\Jobs\LookAtRoomsJob;
use App\Modules\Calls\Jobs\RingJob;
use Illuminate\Console\Scheduling\Schedule;

/* plan-WP-16 decision 10: a running call never waits behind a film or an export. Its jobs have a queue and workers of their own. */

it('puts the jobs of a running call on their own queue, with workers that do nothing else', function (): void {
    $jobs = [new LookAtRoomsJob, new LookAtRoomJob('c-1'), new RingJob, new DecideOverdueJob];
    expect(array_unique(array_map(fn ($job) => $job->queue, $jobs)))->toBe([QueueName::Calls->value]);

    $workers = collect(config('horizon.defaults'))->filter(fn (array $one): bool => in_array('calls', $one['queue'], true));
    expect($workers)->toHaveCount(1)->and($workers->first()['queue'])->toBe(['calls']);
    foreach (config('horizon.environments') as $name => $supervisors) {
        expect($supervisors)->toHaveKey($workers->keys()->first(), message: "no worker of `calls` in {$name}");
    }
    foreach ($jobs as $job) {
        expect($job->timeout)->toBeLessThan($workers->first()['timeout']);
    }
});

it('looks every fifteen seconds, and at the bell and the open questions every minute', function (): void {
    $events = collect(app(Schedule::class)->events());
    $of = fn (string $job) => $events->first(fn ($event): bool => str_contains((string) $event->description, $job));

    expect([$of('LookAtRoomsJob')?->expression, $of('LookAtRoomsJob')?->repeatSeconds])->toBe(['* * * * *', 15])
        ->and([$of('RingJob')?->expression, $of('RingJob')?->repeatSeconds])->toBe(['* * * * *', null])
        ->and([$of('DecideOverdueJob')?->expression, $of('DecideOverdueJob')?->repeatSeconds])->toBe(['* * * * *', null]);
});
