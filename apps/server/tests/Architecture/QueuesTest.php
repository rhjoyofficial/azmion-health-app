<?php

declare(strict_types=1);

use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Jobs\PublishConsentVersionJob;
use App\Modules\Admin\Jobs\PromoteScheduledCms;
use App\Modules\Foundation\Jobs\PruneAuthRecords;
use App\Modules\Foundation\Jobs\StaffWithoutNumberJob;
use App\Modules\Foundation\Jobs\TwoStepRoleGuardJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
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
        // Horizon does not start a supervisor without processes. The app queues on the connection `redis`; a connection of
        // the same driver on the same Redis reads the same lists, whatever its own retry_after (plan-WP-08 decision 30).
        ->filter(fn (SupervisorOptions $options): bool => $options->maxProcesses > 0 && in_array($options->connection, queuesConnections(), true))
        ->all(), $plan->parsed);
}

/** @return list<string> the queue connections that read the lists `redis` writes */
function queuesConnections(): array
{
    return array_keys(array_filter(config('queue.connections'), fn (array $connection): bool => $connection['driver'] === 'redis'
        && $connection['connection'] === config('queue.connections.redis.connection')));
}

/**
 * Every job of the app that states its own time limit, with the queue it names (null = none named).
 *
 * @return array<class-string, array{timeout: int, queue: ?string}>
 */
function queuesTimedJobs(): array
{
    $app = str_replace('\\', '/', dirname(__DIR__, 2)).'/app/';
    $jobs = [];
    foreach (SourceScan::serverFiles(['app'], []) as $file) {
        $class = 'App\\'.str_replace('/', '\\', substr(str_replace('\\', '/', $file), strlen($app), -4));
        if (! class_exists($class) || ! is_subclass_of($class, ShouldQueue::class)) {
            continue;
        }
        $timeout = (new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? null;
        if (is_int($timeout)) {
            $jobs[$class] = ['timeout' => $timeout, 'queue' => QueueScan::names([$file])[0]['queue'] ?? null];
        }
    }

    return $jobs;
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

test('the own time limit of a job is below the retry_after of every connection that reads its queue', function (): void {
    $jobs = queuesTimedJobs();

    expect($jobs[ExportDataJob::class] ?? null)->toBe(['timeout' => 300, 'queue' => 'reports']);
    foreach (queuesSupervisors() as $environment => $supervisors) {
        foreach ($jobs as $class => $job) {
            $readers = array_filter($supervisors, fn (SupervisorOptions $options): bool => in_array($job['queue'] ?? queuesUnnamed(), explode(',', $options->queue), true));
            expect($readers)->not->toBe([], "{$environment} {$class}");
            foreach ($readers as $name => $options) {
                expect($job['timeout'])->toBeLessThan(config("queue.connections.{$options->connection}.retry_after"), "{$environment} {$name} {$class}");
            }
        }
    }
});

// A supervisor tries a job once (config/horizon.php): a job that says nothing is lost at its first hiccup, and two-step
// would stay off for a whole day, or a published text would ask nobody.
test('a job that must not be lost is tried three times, with a pause between (spec/01 section 7)', function (string $job): void {
    $defaults = (new ReflectionClass($job))->getDefaultProperties();

    expect($defaults['tries'] ?? null)->toBe(3)
        ->and($defaults['backoff'] ?? null)->toBe([60, 300, 900]);
})->with([TwoStepRoleGuardJob::class, StaffWithoutNumberJob::class, PromoteScheduledCms::class, PublishConsentVersionJob::class]);

test('an export has one worker of its own, on a connection that waits longer than the export may take', function (): void {
    foreach (queuesSupervisors() as $environment => $supervisors) {
        $readers = array_filter($supervisors, fn (SupervisorOptions $options): bool => in_array('reports', explode(',', $options->queue), true));

        expect($readers)->toHaveCount(1, $environment);
        $reader = array_values($readers)[0];
        expect($reader->queue)->toBe('reports', $environment)
            ->and($reader->connection)->toBe('redis-reports', $environment)
            ->and($reader->maxProcesses)->toBe(1, $environment)
            ->and($reader->timeout)->toBe(300, $environment)
            ->and(config('queue.connections.redis-reports.retry_after'))->toBe(330);
    }
});

// Horizon shows the class, the tags and the payload of a job on its page, and a failed job lies in the database for 30 days. Horizon
// makes a tag from every row a job carries, and a job may name its own (plan-WP-12, T11).
test('a job carries no row of the database and names itself by its class, and one that carries a text or a phone number is encrypted', function (): void {
    $app = str_replace('\\', '/', dirname(__DIR__, 2)).'/app/';
    $plain = '/\A(?:id|\w+Ids?|day|key|code|batch)\z/';
    $seen = 0;
    foreach (SourceScan::serverFiles(['app'], []) as $file) {
        $class = 'App\\'.str_replace('/', '\\', substr(str_replace('\\', '/', $file), strlen($app), -4));
        if (! class_exists($class) || ! is_subclass_of($class, ShouldQueue::class)) {
            continue;
        }
        $seen++;
        $job = new ReflectionClass($class);
        expect($job->hasMethod('tags'))->toBeFalse($class)->and($job->hasMethod('displayName'))->toBeFalse($class);
        foreach ($job->getConstructor()?->getParameters() ?? [] as $field) {
            $type = (string) $field->getType();
            expect(is_a(ltrim($type, '?'), Model::class, true))->toBeFalse("{$class} \${$field->getName()}");
            // A yes or no says nothing about anybody.
            if ($type !== 'bool' && ! $job->implementsInterface(ShouldBeEncrypted::class)) {
                expect(preg_match($plain, $field->getName()))->toBe(1, "{$class} \${$field->getName()} travels in clear text");
            }
        }
    }

    expect($seen)->toBeGreaterThan(10);
});

// plan-WP-23 decision 7: a film of 2,000 MB is put together and read for minutes.
test('films have one worker of their own, on a connection that waits longer than a job of 900 seconds', function (): void {
    foreach (queuesSupervisors() as $environment => $supervisors) {
        $readers = array_filter($supervisors, fn (SupervisorOptions $options): bool => in_array('media', explode(',', $options->queue), true));

        expect($readers)->toHaveCount(1, $environment);
        $reader = array_values($readers)[0];
        expect($reader->queue)->toBe('media', $environment)
            ->and($reader->connection)->toBe('redis-media', $environment)
            ->and($reader->maxProcesses)->toBe(1, $environment)
            ->and($reader->timeout)->toBe(900, $environment)
            ->and(config('queue.connections.redis-media.retry_after'))->toBe(960);
    }
});

// plan-WP-13 decision 12: the bank may keep each job waiting for 15 seconds, and nobody but the payments waits with it.
test('the payment company has workers of its own: four on the website, one on a computer', function (): void {
    foreach (['production' => 4, 'local' => 1] as $environment => $workers) {
        $readers = array_filter(queuesSupervisors()[$environment], fn (SupervisorOptions $options): bool => in_array('payments', explode(',', $options->queue), true));

        expect($readers)->toHaveCount(1, $environment);
        $reader = array_values($readers)[0];
        expect([$reader->queue, $reader->connection, $reader->maxProcesses, $reader->timeout])->toBe(['payments', 'redis', $workers, 60], $environment);
    }
});

// plan-WP-16 decision 27: a piece of a call lies in clear until it is sealed, so it never waits behind a film.
test('recordings have workers of their own, on a connection that waits longer than a job of 600 seconds', function (): void {
    foreach (queuesSupervisors() as $environment => $supervisors) {
        $readers = array_values(array_filter($supervisors, fn (SupervisorOptions $options): bool => in_array('recordings', explode(',', $options->queue), true)));

        expect($readers)->toHaveCount(1, $environment);
        expect($readers[0]->queue)->toBe('recordings', $environment)
            ->and($readers[0]->connection)->toBe('redis-recordings', $environment)
            ->and($readers[0]->maxProcesses)->toBeGreaterThanOrEqual(2, $environment)
            ->and($readers[0]->timeout)->toBe(600, $environment)
            ->and(config('queue.connections.redis-recordings.retry_after'))->toBe(660);
    }
});
