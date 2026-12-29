<?php

declare(strict_types=1);

use App\Core\Http\RateLimits;
use App\Core\Settings\SettingsService;
use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Modules\Accounts\Support\InviteLimit;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as AppRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/*
 * Every answer has the language of its request, also one that is written before the page is reached: a used-up limit, a sign-in that
 * is needed, a page that was open too long. The video walk of 26 Dec 2026 read a used-up limit in Bangla on an English page:
 * the limit was counted before SetLocale ran, so its words were in the default language of the server.
 */

const EARLY_SURFACES = ['patient' => '/app', 'admin' => '/admin'];

/** One try a minute, in every shape a limiter reads. */
const EARLY_ONCE = [
    'per_ip' => [1, 1], 'per_phone' => [1, 1], 'per_account' => [1, 1], 'per_device' => [1, 1], 'per_user' => [1, 1], 'hour' => 1, 'day' => 1,
];

/** They answer a visitor with a page or plain text, and only a search is counted: SiteRateLimitTest has their language. */
const EARLY_ON_THE_WEBSITE = ['site', 'site_search'];

beforeEach(function (): void {
    $this->withoutVite();
    config(['app.debug' => false]);
    $this->database = config('database.default');
    foreach (RateLimits::LIMITERS as $limiter) {
        foreach (EARLY_SURFACES as $surface => $path) {
            Route::middleware(['web', "throttle:{$limiter}"])->post("{$path}/_early/{$limiter}", fn () => 'ok')->defaults('surface', $surface);
        }
        Route::middleware(['api', "throttle:{$limiter}"])->post("/api/v1/_early/{$limiter}", fn () => 'ok');
    }
    foreach (EARLY_SURFACES as $surface => $path) {
        Route::middleware('web')->post("{$path}/_early-expired", fn () => abort(419))->defaults('surface', $surface);
        Route::middleware(['web', 'signed'])->get("{$path}/_early-signed", fn () => 'ok')->defaults('surface', $surface);
        Route::middleware('web')->post("{$path}/_early-invite", function (Request $request, InviteLimit $limit): string {
            $limit->count($request->user());

            return 'ok';
        })->defaults('surface', $surface);
    }
    Route::middleware('api')->post('/api/v1/_early-invite', function (InviteLimit $limit): string {
        $limit->count(User::query()->firstOrFail());

        return 'ok';
    });
    app('router')->getRoutes()->refreshNameLookups();
});

afterEach(fn () => config(['database.default' => $this->database]));

/** Every limiter, or one plain pair, lets one request a minute through. */
function earlyLimitsOnce(): void
{
    foreach (RateLimits::LIMITERS as $limiter) {
        $value = $limiter === 'invites' ? [1, 1] : EARLY_ONCE;
        DB::table('setting_definitions')->where('key', "rate_limits.{$limiter}")->update(['default_value' => json_encode($value)]);
    }
    app(SettingsService::class)->forget(array_map(fn (string $limiter): string => "rate_limits.{$limiter}", RateLimits::LIMITERS));
}

/** The language of the last request stays in this process, and a new process has none: an answer that nobody gave one to shows the key. */
function earlyNothingLeft(): void
{
    app()->setLocale('xx');
}

function earlyWords(string $locale, int $minutes = 1): string
{
    return str_replace('{m}', (string) $minutes, (string) trans('auth_errors.too_many_attempts', [], $locale));
}

/** Somebody who chose this language in their account, and has no cookie on this browser. */
function earlyPersonWhoChose(string $locale): User
{
    $user = User::factory()->create(['locale' => $locale]);
    DB::table('users')->where('id', $user->id)->update(['ui_chosen' => '{locale}']);

    return $user->refresh();
}

/** Who asks from where, and the language they read. */
dataset('early readers', [
    'patient, nothing chosen' => ['patient', null, null, 'bn'],
    'patient, cookie en' => ['patient', 'en', null, 'en'],
    'patient, chose en in the account' => ['patient', null, 'en', 'en'],
    'admin, nothing chosen' => ['admin', null, null, 'en'],
    'admin, cookie bn' => ['admin', 'bn', null, 'bn'],
    'admin, chose bn in the account' => ['admin', null, 'bn', 'bn'],
]);

function earlyReader(?string $cookie, ?string $chosen): void
{
    if ($cookie !== null) {
        test()->withCredentials()->withUnencryptedCookie('locale', $cookie);
    }
    if ($chosen !== null) {
        test()->actingAs(earlyPersonWhoChose($chosen));
    }
}

/** @return TestResponse the answer to one request more than is allowed */
function earlyOverLimit(string $url, array $headers = []): TestResponse
{
    Cache::flush();
    earlyLimitsOnce();
    test()->post($url, [], $headers)->assertOk();
    earlyNothingLeft();

    return test()->post($url, [], $headers);
}

it('says a used-up limit in the language of the reader, for every limiter of the web', function (string $surface, ?string $cookie, ?string $chosen, string $locale): void {
    earlyReader($cookie, $chosen);

    foreach (array_diff(RateLimits::LIMITERS, EARLY_ON_THE_WEBSITE) as $limiter) {
        $answer = earlyOverLimit(EARLY_SURFACES[$surface]."/_early/{$limiter}", ['X-Inertia' => 'true']);

        // The one of the hour says 60 minutes.
        expect([$limiter, $answer->getStatusCode(), $answer->json('title')])
            ->toBe([$limiter, 429, earlyWords($locale, $limiter === 'ai_helper' ? 60 : 1)]);
        $answer->assertHeader('Retry-After')->assertHeader('X-RateLimit-Limit', '1');
    }
})->with('early readers');

it('says a used-up limit in the language of Accept-Language, for every limiter of the API', function (?string $header, string $locale): void {
    foreach (array_diff(RateLimits::LIMITERS, EARLY_ON_THE_WEBSITE) as $limiter) {
        $answer = earlyOverLimit("/api/v1/_early/{$limiter}", $header === null ? [] : ['Accept-Language' => $header]);

        // The one of the hour says 60 minutes.
        expect([$limiter, $answer->getStatusCode(), $answer->json('title')])
            ->toBe([$limiter, 429, earlyWords($locale, $limiter === 'ai_helper' ? 60 : 1)]);
    }
})->with(['en' => ['en-GB,en;q=0.9', 'en'], 'bn' => ['bn-BD', 'bn'], 'no header' => [null, 'bn']]);

it('says the limit of invitations in the language of the request', function (string $url, array $headers, ?string $cookie, string $locale): void {
    $user = User::factory()->create();
    if ($cookie !== null) {
        $this->withCredentials()->withUnencryptedCookie('locale', $cookie);
    }
    $this->actingAs($user);

    $answer = earlyOverLimit($url, $headers);

    $answer->assertStatus(429)->assertJsonPath('title', earlyWords($locale));
})->with([
    'web, cookie en' => ['/app/_early-invite', [], 'en', 'en'],
    'web, nothing chosen' => ['/app/_early-invite', [], null, 'bn'],
    'API, en' => ['/api/v1/_early-invite', ['Accept-Language' => 'en'], null, 'en'],
    'API, nothing asked' => ['/api/v1/_early-invite', [], null, 'bn'],
]);

it('says the limit of pictures in the language of the cookie, and asks for nobody', function (?string $cookie, string $locale): void {
    if ($cookie !== null) {
        $this->withCredentials()->withUnencryptedCookie('locale', $cookie);
    }
    $picture = '/media/0198c0de-0000-7000-8000-000000000001';
    earlyLimitsOnce();
    $this->get($picture);
    earlyNothingLeft();
    Auth::forgetGuards();

    $answer = $this->get($picture);

    $answer->assertStatus(429)->assertJsonPath('title', earlyWords($locale));
    expect((fn (): array => $this->guards)->call(app('auth')))->toBe([]);
})->with(['cookie en' => ['en', 'en'], 'cookie bn' => ['bn', 'bn'], 'nothing chosen' => [null, 'bn']]);

it('says a limit that has no name in the same words and the same shape', function (?string $cookie, string $locale): void {
    if ($cookie !== null) {
        $this->withCredentials()->withUnencryptedCookie('locale', $cookie);
    }
    for ($time = 0; $time < 30; $time++) {
        $this->from('/')->post('/locale', ['locale' => 'en'])->assertRedirect('/');
    }

    foreach ([['X-Inertia' => 'true'], ['Accept' => 'application/json'], []] as $headers) {
        earlyNothingLeft();
        $this->from('/')->post('/locale', ['locale' => 'en'], $headers)->assertStatus(429)
            ->assertHeader('Content-Type', 'application/problem+json')->assertHeader('Retry-After')
            ->assertJsonPath('title', earlyWords($locale));
    }
})->with(['cookie en' => ['en', 'en'], 'cookie bn' => ['bn', 'bn'], 'nothing chosen' => [null, 'bn']]);

it('leaves a refusal that brings its own answer as it is', function (array $headers): void {
    $own = fn (): Response => response('<h1>Call 999</h1>', 429, ['X-Own' => 'yes']);
    Route::middleware('web')->post('/app/_early-own', fn () => throw new HttpResponseException($own()));
    RateLimiter::for('early_own', fn (Request $request): Limit => Limit::perMinute(1)->by((string) $request->ip())->response($own));
    Route::middleware(['web', 'throttle:early_own'])->post('/app/_early-own-limit', fn () => 'ok');

    $this->post('/app/_early-own', [], $headers)->assertStatus(429)->assertHeader('X-Own', 'yes')->assertSee('Call 999');
    $this->post('/app/_early-own-limit', [], $headers)->assertOk();
    $this->post('/app/_early-own-limit', [], $headers)->assertStatus(429)->assertHeader('X-Own', 'yes')->assertSee('Call 999');
    $this->post('/app/_early/upload', [], $headers)->assertOk()->assertHeader('X-RateLimit-Limit');
})->with(['Inertia' => [['X-Inertia' => 'true']], 'JSON' => [['Accept' => 'application/json']], 'a form' => [[]]]);

it('refuses another number than the one of the sign-in in the language of the reader', function (string $surface, ?string $cookie, ?string $chosen, string $locale): void {
    earlyReader($cookie, $chosen);
    earlyNothingLeft();

    $this->withSession([RateLimits::SESSION_PHONE_HASH => str_repeat('ab', 32)])
        ->postJson(EARLY_SURFACES[$surface].'/_early/otp_verify', ['phone' => '01712345678'])
        ->assertStatus(422)->assertJsonPath('title', trans('auth_errors.phone_invalid', [], $locale));
})->with('early readers');

it('says that a page was open too long, and that a link has ended, in the language of the reader', function (string $surface, ?string $cookie, ?string $chosen, string $locale): void {
    earlyReader($cookie, $chosen);
    $path = EARLY_SURFACES[$surface];
    earlyNothingLeft();

    $this->from($path)->post("{$path}/_early-expired")->assertRedirect($path)
        ->assertInertiaFlash('toast.message', trans('feedback.error_page.419.message', [], $locale));

    earlyNothingLeft();
    $page = $this->get("{$path}/_early-signed")->assertStatus(403)->viewData('page');
    expect($page['component'])->toBe('error')->and($page['props']['prefs']['locale'])->toBe($locale);
})->with('early readers');

it('says a used-up limit in the language of the cookie when the database is away', function (?string $cookie, string $locale): void {
    if ($cookie !== null) {
        $this->withCredentials()->withUnencryptedCookie('locale', $cookie);
    }
    // A limit whose number is known already: ours read it from the settings, which stay in the cache for five minutes.
    RateLimiter::for('early_known', fn (Request $request): Limit => Limit::perMinute(1)->by((string) $request->ip())
        ->response(fn (Request $asked, array $headers): Response => RateLimits::tooMany($asked, $headers)));
    Route::middleware(['web', 'throttle:early_known'])->post('/app/_early-known', fn () => 'ok')->defaults('surface', 'patient');
    $this->post('/app/_early-known')->assertOk();
    config([
        'database.connections.gone' => [...config('database.connections.pgsql'), 'url' => null, 'host' => '127.0.0.1', 'port' => 1],
        'database.default' => 'gone',
    ]);
    earlyNothingLeft();

    // Signed in as a browser is: only the database knows who that is.
    $this->withSession([Auth::guard('web')->getName() => '0198c0de-0000-7000-8000-000000000001'])
        ->post('/app/_early-known')->assertStatus(429)->assertJsonPath('title', earlyWords($locale));
})->with(['cookie en' => ['en', 'en'], 'nothing chosen' => [null, 'bn']]);

it('knows the language on every web route before anything there can refuse', function (): void {
    $router = app(Router::class);
    $refusing = [AuthenticatesRequests::class, ThrottleRequests::class, SubstituteBindings::class];
    $late = [];
    $count = 0;

    foreach ($router->getRoutes()->getRoutes() as $route) {
        /** @var AppRoute $route */
        if (! in_array('web', $route->gatherMiddleware(), true)) {
            continue;
        }
        $count++;
        $isKnown = false;
        foreach ($router->gatherRouteMiddleware($route) as $middleware) {
            $class = is_string($middleware) ? explode(':', $middleware)[0] : '';
            $isKnown = $isKnown || $class === SetLocale::class;
            foreach ($refusing as $one) {
                if (! $isKnown && is_a($class, $one, true)) {
                    $late[$route->uri()] = $class;
                }
            }
        }
    }

    expect($late)->toBe([])->and($count)->toBeGreaterThan(400);
});
