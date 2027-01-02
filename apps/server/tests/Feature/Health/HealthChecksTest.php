<?php

declare(strict_types=1);

use App\Core\Health\Checks\AiServiceCheck;
use App\Core\Health\Checks\CacheCheck;
use App\Core\Health\Checks\CallServerCheck;
use App\Core\Health\Checks\DatabaseCheck;
use App\Core\Health\Checks\MailCheck;
use App\Core\Health\Checks\QueueCheck;
use App\Core\Health\Checks\RealtimeCheck;
use App\Core\Health\Checks\StorageCheck;
use App\Core\Time\Clock;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

it('database check passes on the test database', function () {
    (new DatabaseCheck)->run();
})->throwsNoExceptions();

it('cache check writes, reads back and removes its key', function () {
    (new CacheCheck)->run();
})->throwsNoExceptions();

it('storage check leaves no file behind', function () {
    config(['health.storage_disk' => 'local']);
    $root = config()->string('filesystems.disks.local.root');
    $before = glob($root.'/health/*') ?: [];

    (new StorageCheck)->run();

    expect(glob($root.'/health/*') ?: [])->toBe($before);
});

it('queue check fails when no Horizon supervisor runs', function () {
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->andReturn([]);

    (new QueueCheck($repository))->run();
})->throws(RuntimeException::class);

it('queue check passes when a Horizon supervisor runs', function () {
    $repository = Mockery::mock(MasterSupervisorRepository::class);
    $repository->shouldReceive('all')->andReturn([(object) ['name' => 'master']]);

    (new QueueCheck($repository))->run();
})->throwsNoExceptions();

it('mail and realtime checks fail fast when nothing listens', function (string $class, array $settings) {
    config($settings);
    $started = microtime(true);

    expect(fn () => (new $class)->run())->toThrow(RuntimeException::class);
    expect(microtime(true) - $started)->toBeLessThan(3.0);
})->with([
    'mail' => [MailCheck::class, ['mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]],
    'realtime' => [RealtimeCheck::class, [
        'broadcasting.connections.reverb.options.host' => '127.0.0.1',
        'broadcasting.connections.reverb.options.port' => 1,
    ]],
]);

it('call server check passes when LiveKit answers 200', function () {
    config(['services.livekit.url' => 'http://livekit.test']);
    Http::fake(['livekit.test*' => Http::response('OK', 200)]);

    (new CallServerCheck)->run();
})->throwsNoExceptions();

it('call server check fails when LiveKit answers with an error', function () {
    config(['services.livekit.url' => 'http://livekit.test']);
    Http::fake(['livekit.test*' => Http::response('down', 500)]);

    (new CallServerCheck)->run();
})->throws(RequestException::class);

it('AI check believes the mark of the workers for three minutes, and calls nobody', function () {
    Http::preventStrayRequests();
    $now = app(Clock::class)->now()->getTimestamp();
    $check = app(AiServiceCheck::class);
    expect(fn () => $check->run())->toThrow(RuntimeException::class);

    Cache::put(AiServiceCheck::ANSWERED_AT, $now - 170);
    $check->run();
    Cache::put(AiServiceCheck::ANSWERED_AT, $now - 190);
    expect(fn () => $check->run())->toThrow(RuntimeException::class);
});
