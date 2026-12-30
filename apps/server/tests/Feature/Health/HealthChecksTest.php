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
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Tests\Support\AiServiceFake;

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

it('AI check passes when the service signs its answer, and leaves nothing there', function () {
    $ai = AiServiceFake::answers();

    app(AiServiceCheck::class)->run();
    expect($ai->said())->toBe(['GET /v1/jobs'])->and($ai->tasks)->toBe([]);
});

it('AI check fails when a stranger answers, or one with other secrets', function (Closure $answer) {
    AiServiceFake::answers()->instead = [$answer];

    expect(fn () => app(AiServiceCheck::class)->run())->toThrow(RuntimeException::class);
})->with([
    'not signed' => [fn (): PromiseInterface => Http::response(['error' => 'unknown_job'], 404)],
    'another secret' => [fn (Request $request): PromiseInterface => AiServiceFake::signed($request, basename($request->url()), 404, ['error' => 'unknown_job'], 'another secret of 32 characters!')],
    'everything is fine' => [fn (): PromiseInterface => Http::response('OK')],
]);
