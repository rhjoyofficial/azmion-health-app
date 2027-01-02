<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Http\RateLimits;
use App\Core\Settings\Checks\RateLimitShape;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

// plan-WP-07 decision 29, R18, spec/03 8.3, spec/05 1.4 and 1.8: the 14 named limiters, read from settings, and the
// limiters `media` of plan-WP-09 decision 28, `site`, `site_search` of plan-WP-10 decision 10 and
// `site_video` of its decision 24a, and `doctor_registration` of plan-WP-11 decision 5 (all five per IP only), and
// `danger_check` of plan-WP-12 decision 11.

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    RateLimits::register();
});

/** @return list<Limit> */
function codesLimitsFor(string $name, Request $request): array
{
    $limiter = RateLimiter::limiter($name);
    expect($limiter)->not->toBeNull("limiter {$name} is not registered");

    return array_values(array_filter(Arr::wrap($limiter($request)), fn (mixed $l): bool => $l instanceof Limit));
}

function codesLimitRequest(string $ip = '203.0.113.7', array $input = [], array $headers = [], ?User $user = null): Request
{
    $request = Request::create('/x', 'POST', $input, [], [], ['REMOTE_ADDR' => $ip]);
    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }
    if ($user !== null) {
        $request->setUserResolver(fn () => $user);
    }

    return $request;
}

function codesLimitSetting(string $key, mixed $value): void
{
    DB::table('setting_definitions')->where('key', $key)->update(['default_value' => json_encode($value)]);
    app(SettingsService::class)->forget([$key]);
}

it('registers all 35 limiters (spec/03 8.3, media, the three of the website, the four of WP-08, doctor_registration, the two of the vault, danger_check, the three of the videos, the five of the calls and qr_check_number), each read from its rate_limits setting', function (string $name, array $expected): void {
    $limits = codesLimitsFor($name, codesLimitRequest(headers: ['X-Device-Id' => 'install-1'], input: ['phone' => '01712345678']));

    expect(array_map(fn (Limit $l): array => [$l->maxAttempts, $l->decaySeconds], $limits))->toBe($expected);
})->with([
    'otp_send (per IP and per device; the phone part is counted in the Action)' => ['otp_send', [[60, 3600], [10, 3600]]],
    'otp_verify (per phone, and per IP from per_ip)' => ['otp_verify', [[5, 1800], [60, 3600]]],
    'pin_verify (a guest without a ticket: per IP only)' => ['pin_verify', [[60, 3600]]],
    'second_step (a guest without a ticket: per IP only)' => ['second_step', [[60, 3600]]],
    'two_factor (a guest without a ticket: per IP only)' => ['two_factor', [[60, 3600]]],
    'api' => ['api', [[120, 60]]],
    'public' => ['public', [[60, 60]]],
    'qr_verify' => ['qr_verify', [[120, 60]]],
    'qr_check_number (no route carries it, the page counts wrong numbers itself; plan-WP-17 decision 35)' => ['qr_check_number', [[1, 60]]],
    'booking_write' => ['booking_write', [[10, 3600]]],
    'danger_check (plan-WP-12 decision 11: a bucket of its own)' => ['danger_check', [[60, 60]]],
    'upload' => ['upload', [[30, 3600]]],
    'ai_helper (per hour and per day)' => ['ai_helper', [[30, 3600], [200, 86400]]],
    'hw_lookup (per health worker; the phone part is counted in the lookup Action)' => ['hw_lookup', [[20, 3600]]],
    'webhooks' => ['webhooks', [[300, 60]]],
    'exports' => ['exports', [[5, 86400]]],
    'media (pictures, per IP; plan-WP-09 decision 28)' => ['media', [[1200, 60]]],
    'site (website pages, per IP; plan-WP-10 decision 10)' => ['site', [[300, 60]]],
    'site_search (a request without search text is not counted; plan-WP-10 decision 10)' => ['site_search', []],
    'site_video (pieces of a video, per IP; plan-WP-10 decision 24a)' => ['site_video', [[240, 60]]],
    // plan-WP-08 decision 41: per inviter, per account and per staff user (the caller key).
    'invites (per inviter; plan-WP-08)' => ['invites', [[10, 86400]]],
    'birth_date_tries (no route carries it, AccountsProblem birth_date_limit answers; plan-WP-26)' => ['birth_date_tries', [[5, 86400]]],
    'nid_save (per account; plan-WP-08)' => ['nid_save', [[3, 86400]]],
    'patient_lookup (per staff user; plan-WP-08)' => ['patient_lookup', [[30, 3600]]],
    // plan-WP-18 decision 47: pages sent and pictures opened, per user.
    'upload_pages (per user; plan-WP-18)' => ['upload_pages', [[300, 3600]]],
    'vault_files (per user; plan-WP-18)' => ['vault_files', [[600, 60]]],
    'vault_values (per user; plan-WP-18)' => ['vault_values', [[60, 3600]]],
    // invite_sms is an object counted only by hitPhone in the Action; a route that named it would fail closed.
    'invite_sms (no route carries it: one try a minute; plan-WP-08)' => ['invite_sms', [[1, 60]]],
    'doctor_registration (new doctor applications, per IP; plan-WP-11 decision 5, R7)' => ['doctor_registration', [[10, 86400]]],
    'video_upload (pieces of a film, per person; plan-WP-23 decision 25)' => ['video_upload', [[600, 3600]]],
    'video_play (pieces a signed-in person watches; plan-WP-23 decision 25)' => ['video_play', [[240, 60]]],
    'video_reports (reports of a video, per person; plan-WP-23 decision 25)' => ['video_reports', [[10, 3600]]],
    'call_token (a place in a call, per person; plan-WP-16)' => ['call_token', [[12, 60]]],
    'call_write (what a page of a call says, per person; plan-WP-16)' => ['call_write', [[60, 60]]],
    'call_numbers (the numbers of a call, per person; plan-WP-16)' => ['call_numbers', [[10, 60]]],
    'call_code (the code of a guest; without a login per IP only; plan-WP-16)' => ['call_code', [[60, 3600]]],
    'webhook_calls (the notices of the call server, per IP; plan-WP-16)' => ['webhook_calls', [[600, 60]]],
]);

it('counts invitation SMS per invitee phone through hitPhone, apart from the sign-in code budget (plan-WP-08 decision 14)', function (): void {
    $hash = BlindIndex::of(BlindIndex::PHONE, '+8801712345678');

    expect(RateLimits::hitPhone('invite_sms', 'per_phone', $hash))->toBeNull()
        ->and(RateLimits::hitPhone('invite_sms', 'per_phone', $hash))->toBeInt()->toBeGreaterThan(3600)->toBeLessThanOrEqual(86400)
        ->and(RateLimits::hitPhone('otp_send', 'per_phone', $hash))->toBeNull()
        ->and(RateLimits::hitPhone('invite_sms', 'per_phone', BlindIndex::of(BlindIndex::PHONE, '+8801812345678')))->toBeNull();
});

it('counts wrong tries only: one that was right is given back, and the parts do not know each other (plan-WP-17 decision 35)', function (): void {
    foreach (range(1, 6) as $ignored) {
        expect(RateLimits::hitPart('qr_check_number', 'per_hour', 'paper-1:203.0.113.7'))->toBeNull();
        RateLimits::giveBack('qr_check_number', 'per_hour', 'paper-1:203.0.113.7');
    }
    foreach (range(1, 5) as $ignored) {
        expect(RateLimits::hitPart('qr_check_number', 'per_hour', 'paper-1:203.0.113.7'))->toBeNull();
    }

    expect(RateLimits::hitPart('qr_check_number', 'per_hour', 'paper-1:203.0.113.7'))->toBeInt()->toBeGreaterThan(3000)->toBeLessThanOrEqual(3600)
        ->and(RateLimits::hitPart('qr_check_number', 'per_hour', 'paper-1:203.0.113.8'))->toBeNull()
        ->and(RateLimits::hitPart('qr_check_number', 'per_day', 'paper-1:203.0.113.7'))->toBeNull();
    RateLimits::giveBack('qr_check_number', 'per_day', 'never-counted');
    expect(RateLimits::hitPart('qr_check_number', 'per_day', 'never-counted'))->toBeNull();
});

it('reads the per-IP count of the sign-in limiters from their own per_ip member, never the per-account one (B-A5)', function (string $name, string $main, array $mainPair): void {
    $request = codesLimitRequest('203.0.113.7', ['phone' => '01712345678', 'ticket' => codesLimitTicket('a')]);
    $pairs = fn (): array => array_map(fn (Limit $l): array => [$l->maxAttempts, $l->decaySeconds], codesLimitsFor($name, $request));

    expect($pairs())->toBe([[$mainPair[0], $mainPair[1] * 60], [60, 3600]]);

    // An admin change of per_ip applies at the next request, and leaves the per-account count alone.
    codesLimitSetting("rate_limits.{$name}", [$main => $mainPair, 'per_ip' => [7, 15]]);
    expect($pairs())->toBe([[$mainPair[0], $mainPair[1] * 60], [7, 900]]);

    // A value without per_ip (a pair, or an object without the member) falls back to 60 per 60 minutes.
    codesLimitSetting("rate_limits.{$name}", $mainPair);
    expect($pairs())->toBe([[$mainPair[0], $mainPair[1] * 60], [60, 3600]]);
    codesLimitSetting("rate_limits.{$name}", [$main => [4, 10]]);
    expect($pairs())->toBe([[4, 600], [60, 3600]]);
})->with([
    'otp_verify' => ['otp_verify', 'per_phone', [5, 30]],
    'pin_verify' => ['pin_verify', 'per_account', [5, 30]],
    'second_step' => ['second_step', 'per_account', [5, 30]],
    'two_factor' => ['two_factor', 'per_account', [5, 5]],
]);

it('names exactly the 45 limiters of the settings catalogue', function (): void {
    // The 15 of main, three of plan-WP-10 (site, site_search, site_video), four of plan-WP-08 decision 41, doctor_registration of
    // plan-WP-11 decision 5, upload_pages and vault_files of plan-WP-18 decision 47, danger_check of plan-WP-12 decision 11
    // the three of plan-WP-23 decision 25, otp_number_day, support_write, support_number and contact of plan-WP-15 decisions 6 and 41, the five of the calls (plan-WP-16 step 1), and
    // qr_check_number of plan-WP-17 decision 35, vault_values of plan-WP-18 decision 47 and coupon_check of plan-WP-14 decision 8, service_orders and partner_actions of plan-WP-22,
    // emergency_access of plan-WP-19 decision 22, and birth_date_tries of plan-WP-26.
    expect(RateLimits::LIMITERS)->toHaveCount(45)
        ->and(RateLimits::LIMITERS)->toBe(RateLimitShape::LIMITERS);
});

it('reads the setting at each request, so an admin change applies at once', function (): void {
    expect(codesLimitsFor('api', codesLimitRequest())[0]->maxAttempts)->toBe(120);

    codesLimitSetting('rate_limits.api', [30, 2]);

    $limit = codesLimitsFor('api', codesLimitRequest())[0];
    expect([$limit->maxAttempts, $limit->decaySeconds])->toBe([30, 120]);
});

it('keys pictures and pieces of a video by IP only and never asks for the user, so their routes wake no session guard (plan-WP-09 decision 28, plan-WP-10 decision 24a)', function (string $name): void {
    $user = User::factory()->create();
    $asked = 0;
    $request = codesLimitRequest('203.0.113.7');
    $request->setUserResolver(function () use (&$asked, $user): User {
        $asked++;

        return $user;
    });
    $key = fn (Request $r): string => codesLimitsFor($name, $r)[0]->key;

    expect($key($request))->toBe($key(codesLimitRequest('203.0.113.7')))
        ->and($key($request))->not->toBe($key(codesLimitRequest('198.51.100.9')))
        ->and($asked)->toBe(0);
})->with(['media', 'site_video']);

it('keys by user id when signed in, else by IP', function (): void {
    $user = User::factory()->create();
    $key = fn (Request $r): string => codesLimitsFor('api', $r)[0]->key;

    expect($key(codesLimitRequest('203.0.113.7')))->not->toBe($key(codesLimitRequest('198.51.100.9')))
        ->and($key(codesLimitRequest('203.0.113.7', user: $user)))->toBe($key(codesLimitRequest('198.51.100.9', user: $user)))
        ->and($key(codesLimitRequest('203.0.113.7', user: $user)))->not->toBe($key(codesLimitRequest('203.0.113.7')));
});

it('keys otp_send by IP and by device id, and skips the device part without one', function (): void {
    $with = codesLimitsFor('otp_send', codesLimitRequest('203.0.113.7', headers: ['X-Device-Id' => 'install-1']));
    $other = codesLimitsFor('otp_send', codesLimitRequest('203.0.113.7', headers: ['X-Device-Id' => 'install-2']));
    $without = codesLimitsFor('otp_send', codesLimitRequest('203.0.113.7'));

    expect($with)->toHaveCount(2)->and($without)->toHaveCount(1)
        ->and($with[0]->key)->toBe($other[0]->key)
        ->and($with[1]->key)->not->toBe($other[1]->key)
        ->and($with[1]->key)->not->toContain('install-1');
});

it('keys otp_verify by phone hash and, separately, by IP; never by account, never with the plain number (R3, R18, B-A4)', function (): void {
    $keys = fn (string $ip, string $phone): array => array_map(fn (Limit $l): string => $l->key, codesLimitsFor('otp_verify', codesLimitRequest($ip, ['phone' => $phone])));

    [$phone, $ip] = $keys('203.0.113.7', '01712345678');
    expect($phone)->toBe($keys('203.0.113.7', '+880 1712-345678')[0])
        ->and($phone)->toBe($keys('198.51.100.9', '01712345678')[0])
        ->and($phone)->not->toBe($keys('203.0.113.7', '01812345678')[0])
        ->and($ip)->toBe($keys('203.0.113.7', '01812345678')[1])
        ->and($ip)->not->toBe($keys('198.51.100.9', '01712345678')[1])
        ->and($phone.$ip)->not->toContain('1712345678');
});

/** A web-style request: the session holds the phone of the sign-in in progress. */
function codesLimitWebRequest(array $input = [], array $session = []): Request
{
    $request = codesLimitRequest('203.0.113.7', $input);
    $request->setLaravelSession(new Store('codes-test', new ArraySessionHandler(10)));
    foreach ($session as $key => $value) {
        $request->session()->put($key, $value);
    }

    return $request;
}

it('takes the phone hash for otp_verify from the session when one is there (B-A4)', function (): void {
    $session = [RateLimits::SESSION_PHONE_HASH => bin2hex(BlindIndex::of(BlindIndex::PHONE, '+8801712345678'))];
    $api = codesLimitsFor('otp_verify', codesLimitRequest('203.0.113.7', ['phone' => '01712345678']))[0]->key;

    expect(codesLimitsFor('otp_verify', codesLimitWebRequest([], $session))[0]->key)->toBe($api)
        ->and(codesLimitsFor('otp_verify', codesLimitWebRequest(['phone' => '+880 1712-345678'], $session))[0]->key)->toBe($api)
        ->and(RateLimits::sessionPhoneHash(codesLimitWebRequest([], $session)))->toBe(BlindIndex::of(BlindIndex::PHONE, '+8801712345678'))
        ->and(RateLimits::sessionPhoneHash(codesLimitRequest()))->toBeNull();
});

it('refuses with 422 phone_invalid a form phone that differs from the session phone (B-A4)', function (array $input): void {
    $session = [RateLimits::SESSION_PHONE_HASH => bin2hex(BlindIndex::of(BlindIndex::PHONE, '+8801712345678'))];

    try {
        codesLimitsFor('otp_verify', codesLimitWebRequest($input, $session));
        $this->fail('a different phone was accepted');
    } catch (HttpResponseException $refused) {
        expect($refused->getResponse()->getStatusCode())->toBe(422)
            ->and(json_decode((string) $refused->getResponse()->getContent(), true)['code'])->toBe('phone_invalid')
            ->and((string) $refused->getResponse()->getContent())->not->toContain('1812345678');
    }
})->with([
    'another number' => [['phone' => '01812345678']],
    'not a number' => [['phone' => 'abc']],
    'not a string' => [['phone' => ['01712345678']]],
]);

it('does not let a rotated phone field escape the otp_verify limit, web or API (B-A4)', function (): void {
    // API: a high per-phone count, so only the per-IP count can stop the rotation.
    codesLimitSetting('rate_limits.otp_verify', ['per_phone' => [50, 30], 'per_ip' => [3, 30]]);
    Route::post('/_codes-test/api-verify', fn () => response('ok'))->middleware('throttle:otp_verify');
    Route::middleware('web')->post('/_codes-test/web-verify', fn () => response('ok'))->middleware('throttle:otp_verify');

    // API: every try with a new number still counts against the IP.
    $api = [];
    foreach (['01711111111', '01722222222', '01733333333', '01744444444'] as $phone) {
        $api[] = $this->postJson('/_codes-test/api-verify', ['phone' => $phone])->status();
    }
    expect($api)->toBe([200, 200, 200, 429]);

    // Web: the session phone is the key; another number in the form is refused, never a fresh count.
    $this->clock->advance('31 minutes');
    codesLimitSetting('rate_limits.otp_verify', ['per_phone' => [3, 30], 'per_ip' => [60, 60]]);
    $this->withSession([RateLimits::SESSION_PHONE_HASH => bin2hex(BlindIndex::of(BlindIndex::PHONE, '+8801712345678'))]);
    $web = [];
    foreach (['', '01712345678', '01812345678', '', '01912345678', ''] as $phone) {
        $web[] = $this->postJson('/_codes-test/web-verify', $phone === '' ? [] : ['phone' => $phone])->status();
    }
    expect($web)->toBe([200, 200, 422, 200, 422, 429]);
});

it('answers 429 problem+json with Retry-After and retry_after_seconds over the limit (spec/05 1.4)', function (): void {
    $this->withCredentials()->withUnencryptedCookie('locale', 'en');
    codesLimitSetting('rate_limits.otp_verify', ['per_phone' => [2, 30], 'per_ip' => [2, 30]]);
    Route::post('/_codes-test/verify', fn () => response('ok'))->middleware('throttle:otp_verify');

    $this->postJson('/_codes-test/verify', ['phone' => '01712345678'])->assertOk()->assertHeader('X-RateLimit-Limit', '2');
    $this->postJson('/_codes-test/verify', ['phone' => '01712345678'])->assertOk()->assertHeader('X-RateLimit-Remaining', '0');

    $refused = $this->postJson('/_codes-test/verify', ['phone' => '01712345678']);
    $refused->assertStatus(429)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'too_many_attempts')
        ->assertJsonPath('status', 429);
    expect($refused->json('retry_after_seconds'))->toBeInt()->toBeGreaterThan(0)->toBeLessThanOrEqual(1800)
        ->and($refused->headers->get('Retry-After'))->toBe((string) $refused->json('retry_after_seconds'))
        ->and($refused->json('title'))->toBe('Too many tries. Try again in 30 minutes.');

    // Another number from the same address is refused too: the IP has its own count (B-A4).
    $this->postJson('/_codes-test/verify', ['phone' => '01812345678'])->assertStatus(429);

    // Free again after the window.
    $this->clock->advance('31 minutes');
    $this->postJson('/_codes-test/verify', ['phone' => '01712345678'])->assertOk();
});

it('counts the phone part of a limiter in the Action through hitPhone', function (): void {
    $hash = BlindIndex::of(BlindIndex::PHONE, '+8801712345678');

    $answers = [];
    for ($i = 0; $i < 6; $i++) {
        $answers[] = RateLimits::hitPhone('otp_send', 'per_phone', $hash);
    }

    expect(array_slice($answers, 0, 5))->toBe([null, null, null, null, null])
        ->and($answers[5])->toBeInt()->toBeGreaterThan(0)->toBeLessThanOrEqual(3600)
        ->and(RateLimits::hitPhone('otp_send', 'per_phone', BlindIndex::of(BlindIndex::PHONE, '+8801812345678')))->toBeNull()
        ->and(RateLimits::hitPhone('hw_lookup', 'per_phone', $hash))->toBeNull();
});

/** A ticket in the issued format: 43 base64url characters. */
function codesLimitTicket(string $seed): string
{
    return rtrim(strtr(base64_encode(hash('sha256', $seed, true)), '+/', '-_'), '=');
}

it('keys a guest at the second step by the API ticket in its exact format, and by IP (B-A3)', function (string $name): void {
    $keys = fn (Request $r): array => array_map(fn (Limit $l): string => $l->key, codesLimitsFor($name, $r));

    $a = $keys(codesLimitRequest('203.0.113.7', ['ticket' => codesLimitTicket('a')]));
    $b = $keys(codesLimitRequest('203.0.113.7', ['ticket' => codesLimitTicket('b')]));
    $malformed = $keys(codesLimitRequest('203.0.113.7', ['ticket' => 'ticket-a']));

    expect($a)->toHaveCount(2)
        ->and($a[0])->not->toBe($b[0])
        ->and($a[1])->toBe($b[1])
        ->and($a[0])->not->toContain(codesLimitTicket('a'))
        ->and($malformed)->toBe([$a[1]]);
})->with(['pin_verify', 'second_step', 'two_factor']);

it('keys a web guest by the session ticket and ignores any ticket in the form (B-A3)', function (string $name): void {
    $session = [RateLimits::SESSION_TICKET => codesLimitTicket('session')];
    $keys = fn (Request $r): array => array_map(fn (Limit $l): string => $l->key, codesLimitsFor($name, $r));

    $plain = $keys(codesLimitWebRequest([], $session));
    $rotated = $keys(codesLimitWebRequest(['ticket' => codesLimitTicket('other')], $session));
    $api = $keys(codesLimitRequest('203.0.113.7', ['ticket' => codesLimitTicket('session')]));

    expect($plain)->toHaveCount(2)->and($rotated)->toBe($plain)->and($api)->toBe($plain)
        ->and($keys(codesLimitWebRequest(['ticket' => codesLimitTicket('other')])))->toHaveCount(1);
})->with(['pin_verify', 'second_step', 'two_factor']);

it('does not let a rotated ticket escape the per-account limit, web or API (B-A3)', function (): void {
    // API: a high per-ticket count, so only the per-IP count can stop the rotation.
    codesLimitSetting('rate_limits.pin_verify', ['per_account' => [50, 30], 'per_ip' => [3, 30]]);
    Route::post('/_codes-test/api-pin', fn () => response('ok'))->middleware('throttle:pin_verify');
    Route::middleware('web')->post('/_codes-test/web-pin', fn () => response('ok'))->middleware('throttle:pin_verify');

    $api = [];
    foreach (['a', 'b', 'c', 'd'] as $seed) {
        $api[] = $this->postJson('/_codes-test/api-pin', ['ticket' => codesLimitTicket($seed)])->status();
    }
    expect($api)->toBe([200, 200, 200, 429]);

    // Web: a high per-IP count, so the session ticket's count stops it whatever ticket the form sends.
    $this->clock->advance('31 minutes');
    codesLimitSetting('rate_limits.pin_verify', ['per_account' => [3, 30], 'per_ip' => [60, 60]]);
    $this->withSession([RateLimits::SESSION_TICKET => codesLimitTicket('session')]);
    $web = [];
    foreach (['e', 'f', 'g', 'h'] as $seed) {
        $web[] = $this->postJson('/_codes-test/web-pin', ['ticket' => codesLimitTicket($seed)])->status();
    }
    expect($web)->toBe([200, 200, 200, 429]);
});
