<?php

declare(strict_types=1);

use App\Core\Http\RateLimits;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Outbox;
use App\Core\Notify\Pot;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Http\Dev\DevMessageRoutes;
use App\Http\Dev\MessageLogController;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// AD-61 message log (plan-WP-07 decision 8, R22, Proof "the dev code screen is absent in production"): four locks,
// APP_ENV local AND sample mode on AND APP_DEBUG AND DEV_MESSAGES; 404 otherwise; the controller checks again.

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    RateLimits::register();
});

function codesMessagesLocks(string $environment = 'local', bool $debug = true, bool $flag = true, bool $sample = true): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.debug' => $debug, 'app.dev_messages' => $flag]);
    DB::table('setting_definitions')->where('key', 'system.sample_mode')->update(['default_value' => json_encode($sample)]);
    app(SettingsService::class)->forget(['system.sample_mode']);
}

function codesMessagesRegister(): void
{
    DevMessageRoutes::registerIfEnabled();
    Route::getRoutes()->refreshNameLookups();
    Route::getRoutes()->refreshActionLookups();
}

function codesMessagesSend(string $to, string $body, string $key = 'otp.sign_in'): void
{
    app(Outbox::class)->code($to, $body, $key, Pot::CodeKnown, (string) Str::uuid7());
}

it('has no message log route in testing, as the app booted', function (): void {
    expect(Route::has('dev.messages'))->toBeFalse();

    $this->get('/dev/messages')->assertNotFound();
});

it('registers nothing unless the environment, debug and flag locks are open', function (string $environment, bool $debug, bool $flag): void {
    codesMessagesLocks($environment, $debug, $flag);
    codesMessagesRegister();

    expect(DevMessageRoutes::enabled())->toBeFalse()
        ->and(Route::has('dev.messages'))->toBeFalse();

    $this->get('/dev/messages')->assertNotFound();
})->with([
    'production' => ['production', true, true],
    'testing' => ['testing', true, true],
    'staging' => ['staging', true, true],
    'local, APP_DEBUG off' => ['local', false, true],
    'local, DEV_MESSAGES off' => ['local', true, false],
]);

it('shows the last messages with the code on a developer PC, without sign-in (AD-61)', function (): void {
    codesMessagesLocks();
    codesMessagesRegister();
    $this->withoutVite();

    codesMessagesSend('+8801712345678', 'Your Dorodi code is 482913. It works for 5 minutes. Never share it.');
    $this->clock->advance('1 minute');
    codesMessagesSend('+8801812345678', 'আপনার দরদী কোড 105274। এটি 5 মিনিট কাজ করবে। কাউকে জানাবেন না।', 'otp.staff_sign_in');
    $this->clock->advance('1 minute');
    MessageLog::factory()->create(['channel' => 'email', 'provider' => 'log_only', 'template_key' => 'security.new_sign_in',
        'body_enc' => 'A new sign-in', 'created_at' => $this->clock->now(), 'updated_at' => $this->clock->now()]);

    expect(Route::has('dev.messages'))->toBeTrue();

    $response = $this->get('/dev/messages')->assertOk();
    $response->assertInertia(fn (Assert $page) => $page->component('dev/messages')
        ->has('rows', 3)
        ->where('phoneFilter', null)
        ->where('actions', ['search' => '/dev/messages'])
        ->where('rows.0.channel', 'email')
        ->where('rows.0.purpose', 'security.new_sign_in')
        ->where('rows.1.channel', 'sms')
        ->where('rows.1.toMasked', '*******678')
        ->where('rows.1.purpose', 'otp.staff_sign_in')
        ->where('rows.1.body', 'আপনার দরদী কোড 105274। এটি 5 মিনিট কাজ করবে। কাউকে জানাবেন না।')
        ->where('rows.1.sentAt', '2027-01-15T06:01:00Z')
        ->where('rows.2.toMasked', '*******678')
        ->where('rows.2.body', 'Your Dorodi code is 482913. It works for 5 minutes. Never share it.')
        ->etc());

    $props = $response->viewData('page')['props'];
    expect(array_keys($props['rows'][0]))->toBe(['id', 'channel', 'toMasked', 'purpose', 'sentAt', 'body'])
        ->and(json_encode($props))->not->toContain('+8801712345678')
        ->and(json_encode($props))->not->toContain('1712345678')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('lists at most the last 50 rows, newest first', function (): void {
    codesMessagesLocks();
    codesMessagesRegister();
    $this->withoutVite();

    for ($i = 0; $i < 55; $i++) {
        codesMessagesSend('+8801712345678', "message {$i}");
        $this->clock->advance('1 second');
    }

    $rows = $this->get('/dev/messages')->assertOk()->viewData('page')['props']['rows'];
    expect($rows)->toHaveCount(50)
        ->and($rows[0]['body'])->toBe('message 54')
        ->and($rows[49]['body'])->toBe('message 5');
});

it('filters by the exact phone number, typed in any accepted form', function (string $typed): void {
    codesMessagesLocks();
    codesMessagesRegister();
    $this->withoutVite();
    codesMessagesSend('+8801712345678', 'for 678');
    codesMessagesSend('+8801712345679', 'for 679');

    $this->get('/dev/messages?'.http_build_query(['filter' => ['phone' => $typed]]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('dev/messages')
            ->has('rows', 1)
            ->where('rows.0.body', 'for 678')
            ->where('phoneFilter', $typed));
})->with(['01712345678', '+880 1712-345678', '০১৭১২৩৪৫৬৭৮']);

it('shows nothing for a filter that is not a phone number', function (): void {
    codesMessagesLocks();
    codesMessagesRegister();
    $this->withoutVite();
    codesMessagesSend('+8801712345678', 'for 678');

    $this->get('/dev/messages?'.http_build_query(['filter' => ['phone' => '12345']]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('rows', 0)->where('phoneFilter', '12345'));
});

it('answers 404 when sample mode is off, read at request time (the fourth lock)', function (): void {
    codesMessagesLocks();
    codesMessagesRegister();
    $this->withoutVite();
    $this->get('/dev/messages')->assertOk();

    codesMessagesLocks(sample: false);

    expect(Route::has('dev.messages'))->toBeTrue();
    $this->get('/dev/messages')->assertNotFound();
});

it('answers 404 from a registered route as soon as any lock closes (a cached route list never serves it)', function (string $environment, bool $debug, bool $flag): void {
    codesMessagesLocks();
    codesMessagesRegister();

    codesMessagesLocks($environment, $debug, $flag);

    expect(Route::has('dev.messages'))->toBeTrue();
    $this->get('/dev/messages')->assertNotFound();
})->with([
    'env production' => ['production', true, true],
    'APP_DEBUG off' => ['local', false, true],
    'DEV_MESSAGES off' => ['local', true, false],
]);

it('refuses in the controller itself when a lock fails, even past the route guard', function (string $environment, bool $debug, bool $flag, bool $sample): void {
    codesMessagesLocks($environment, $debug, $flag, $sample);

    expect(fn () => app(MessageLogController::class)(Request::create('/dev/messages')))
        ->toThrow(NotFoundHttpException::class);
})->with([
    'env production' => ['production', true, true, true],
    'sample mode off' => ['local', true, true, false],
    'APP_DEBUG off' => ['local', false, true, true],
    'DEV_MESSAGES off' => ['local', true, false, true],
]);
