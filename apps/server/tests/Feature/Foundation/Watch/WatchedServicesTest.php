<?php

declare(strict_types=1);

use App\Core\Health\Checks\SchedulerCheck;
use App\Core\Health\Checks\WebCheck;
use App\Modules\Foundation\Watch\Probes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * What the watch looks at, and what somebody outside can ask (plan-WP-26 part 26g).
 */

it('looks at every line of the health page but the backups, which tell by themselves, and at the website and the clock', function (): void {
    $health = array_map(fn (string $check): string => app($check)->name(), config()->array('health.checks'));
    $watched = app(Probes::class)->names();

    expect($watched)->toEqualCanonicalizing([...array_diff($health, ['backups']), 'web', 'scheduler'])->and($watched[0])->toBe('database');
});

it('names each of them in both languages, and the database takes each name', function (string $locale): void {
    foreach ([...app(Probes::class)->names(), 'watch'] as $service) {
        expect(trans("admin_system.service.{$service}", [], $locale))->not->toContain('admin_system.');
        DB::table('service_checks')->insert(['service' => $service, 'checked_at' => now(), 'ok' => true]);
    }
})->with(['bn', 'en']);

it('only names services in its lists that exist', function (): void {
    $known = [...app(Probes::class)->names(), 'backups'];
    $named = [...config()->array('health.watch.by_sms'), ...config()->array('health.watch.once_a_day'), ...array_keys(config()->array('health.watch.needs')), ...array_merge(...array_values(config()->array('health.watch.needs')))];

    expect(array_diff($named, $known))->toBe([])->and(config()->array('health.watch.by_sms'))->toBe(['calls', 'database', 'web']);
});

it('calls the website dead when a page does not come', function (Closure $answers, ?string $fault): void {
    config(['health.watch.web' => ['http://app:8000/up', 'http://app:8000/bn']]);
    Http::fake($answers);
    $check = fn () => app(WebCheck::class)->run();

    $fault === null ? expect($check())->toBeNull() : expect($check)->toThrow(RuntimeException::class, $fault);
})->with([
    'well' => [fn () => fn () => Http::response('ok'), null],
    'a page with a fault' => [fn () => fn ($request) => Http::response('', str_ends_with($request->url(), '/bn') ? 500 : 200), '/bn answers 500'],
    'nobody there' => [fn () => fn () => throw new ConnectionException('cURL error 7'), '/up does not answer'],
]);

it('calls the website dead when the web server in front of it is gone', function (): void {
    config(['health.watch.front' => '127.0.0.1:1']);
    Http::fake();

    expect(fn () => app(WebCheck::class)->run())->toThrow(RuntimeException::class, '127.0.0.1:1');
});

it('calls the clock dead when it leaves no sign for three minutes, and the plan of jobs leaves one every minute', function (): void {
    $sign = storage_path('framework/testing/clock-'.bin2hex(random_bytes(4)));
    config(['health.watch.clock' => $sign]);
    expect(fn () => app(SchedulerCheck::class)->run())->toThrow(RuntimeException::class);

    $event = collect(app(Schedule::class)->events())->sole(fn ($event): bool => $event->description === 'services:clock');
    expect($event->getExpression())->toBe('* * * * *');
    $event->run(app());
    app(SchedulerCheck::class)->run();
    touch($sign, time() - 181);
    clearstatcache();
    expect(fn () => app(SchedulerCheck::class)->run())->toThrow(RuntimeException::class);
    unlink($sign);
});

it('answers /up also while the app is shut, and /bn not: that is how somebody outside tells a release from a dead server', function (): void {
    config(['app.maintenance.driver' => 'array']);
    $this->get('/up')->assertOk();
    $this->artisan('down');
    try {
        $this->get('/up')->assertOk();
        $this->get('/bn')->assertStatus(503);
    } finally {
        $this->artisan('up');
    }
});
