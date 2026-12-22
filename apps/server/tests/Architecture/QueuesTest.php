<?php

declare(strict_types=1);

use App\Modules\Foundation\Jobs\PruneAuthRecords;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\SupervisorOptions;
use Tests\Architecture\Support\QueueScan;
use Tests\Architecture\Support\SourceScan;
use Tests\TestCase;

pest()->extend(TestCase::class);

/*
 * A job on a queue that no Horizon supervisor reads waits for ever, and nothing fails: the nightly clean-up of sign-in
 * records was lost that way until 22 Dec 2026. Other tests run jobs directly, so only these rules see it.
 */

/**
 * The supervisors Horizon starts, per environment, from Horizon's own plan (`defaults` merged into each environment).
 *
 * @return array<string, array<string, SupervisorOptions>>
 */
function queuesSupervisors(): array
{
    $plan = new ProvisioningPlan('test', config('horizon.environments'), config('horizon.defaults', []));

    return array_map(fn ($supervisors): array => collect($supervisors)
        // Horizon does not start a supervisor without processes; `redis` is the connection the app queues on.
        ->filter(fn (SupervisorOptions $options): bool => $options->maxProcesses > 0 && $options->connection === 'redis')
        ->all(), $plan->parsed);
}

/** @return array<string, list<string>> environment => the queues that are read there */
function queuesRead(): array
{
    return array_map(fn (array $supervisors): array => array_values(array_unique(array_merge(
        ...array_values(array_map(fn (SupervisorOptions $options): array => explode(',', $options->queue), $supervisors)),
    ))), queuesSupervisors());
}

/** Where a job goes that names no queue. */
function queuesUnnamed(): string
{
    return config('queue.connections.redis.queue');
}

test('the scan reads every planted way to name a queue, reports each one it cannot read, and nothing else', function (): void {
    $fixture = dirname(__DIR__).'/Fixtures/Architecture/QueueNames.php';
    require_once $fixture;
    $planted = [];
    foreach (file($fixture) ?: [] as $index => $line) {
        if (preg_match('#// (?:NAMES: ([\w-]+)|(BAD): )#', $line, $mark) === 1) {
            $planted[] = ($index + 1).' '.(isset($mark[2]) ? 'unreadable' : $mark[1]);
        }
    }

    $reported = array_map(fn (array $hit): string => $hit['line'].' '.($hit['queue'] ?? 'unreadable'), QueueScan::names([$fixture]));

    expect($planted)->toHaveCount(34)
        ->and($reported)->toBe($planted);
});

test('every queue the code names is read by a Horizon supervisor in every environment', function (): void {
    $root = str_replace('\\', '/', dirname(__DIR__, 2)).'/';
    $names = QueueScan::names(SourceScan::serverFiles(['app', 'routes', 'bootstrap', 'database'], ['bootstrap/cache']));
    $read = queuesRead();

    $problems = [];
    foreach ($names as ['file' => $file, 'line' => $line, 'queue' => $queue]) {
        $where = str_replace($root, '', str_replace('\\', '/', $file)).":{$line}";
        if ($queue === null) {
            $problems[] = "{$where}: the queue name cannot be read; use a plain string or an enum case";

            continue;
        }
        foreach ($read as $environment => $queues) {
            if (! in_array($queue, $queues, true)) {
                $problems[] = "{$where}: no supervisor reads `{$queue}` in {$environment} (config/horizon.php)";
            }
        }
    }

    expect($names)->not->toBe([])
        ->and($read)->toHaveKeys(['production', 'local'])
        ->and($problems)->toBe([]);
});

test('a job that names no queue is read too', function (): void {
    foreach (queuesRead() as $environment => $queues) {
        expect(in_array(queuesUnnamed(), $queues, true))->toBeTrue($environment);
    }
});

test('every scheduled job, the clean-up of sign-in records among them, lands on a queue that is read', function (): void {
    Queue::fake();
    $scheduled = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => is_subclass_of((string) $event->description, ShouldQueue::class));
    // Run as the scheduler does, so a queue given to Schedule::job() counts as well as the job's own.
    $scheduled->each(fn ($event) => $event->run(app()));

    $landed = collect(Queue::pushedJobs())->map(fn (array $pushes): string => $pushes[0]['queue'] ?? queuesUnnamed());

    expect($landed->keys())->toContain(PruneAuthRecords::class)
        ->and($landed)->toHaveCount($scheduled->pluck('description')->unique()->count());
    foreach (queuesRead() as $environment => $queues) {
        expect($landed->reject(fn (string $queue): bool => in_array($queue, $queues, true))->all())->toBe([], $environment);
    }
});

test('the clean-up has workers of its own, so a slow one never delays a sign-in code', function (): void {
    foreach (queuesSupervisors() as $environment => $supervisors) {
        $readers = fn (string $queue): array => array_keys(array_filter(
            $supervisors,
            fn (SupervisorOptions $options): bool => in_array($queue, explode(',', $options->queue), true),
        ));

        expect($readers('maintenance'))->not->toBe([], $environment)
            ->and(array_intersect($readers('maintenance'), $readers('default')))->toBe([], $environment);
    }
});

test('a worker is stopped before its job is handed out again (timeout below retry_after)', function (): void {
    foreach (queuesSupervisors() as $environment => $supervisors) {
        foreach ($supervisors as $name => $options) {
            expect($options->timeout)->toBeLessThan(config("queue.connections.{$options->connection}.retry_after"), "{$environment} {$name}");
        }
    }
});
