<?php

declare(strict_types=1);

use App\Core\Notify\Models\MessageLog;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\SignIn\WebSignIn;
use App\Modules\Foundation\Support\IdleLimits;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Testing\TestResponse;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decisions 27 and 37, R20: web sessions (CSRF, session fixation, idle limits, keepalive, surfaces).

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** The CSRF middleware as it runs outside the test runner (Laravel skips it for unit tests). */
function sessionRulesRealCsrf(): void
{
    app()->instance(PreventRequestForgery::class, new class(app(), app(Encrypter::class)) extends PreventRequestForgery
    {
        public function __construct(Application $app, Encrypter $encrypter)
        {
            parent::__construct($app, $encrypter);
        }

        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
}

it('refuses a sign-in POST without the CSRF token: 419 to JSON, the page-expired toast to a page, nothing done (decision 37)', function (string $url): void {
    sessionRulesRealCsrf();
    $body = ['phone' => '01712345678', 'code' => '123456', 'pin' => '482916'];

    $this->postJson($url, $body)->assertStatus(419);
    $this->post($url, $body)->assertStatus(303);

    expect(MessageLog::query()->count())->toBe(0)
        ->and(session()->has(WebSignIn::STEP))->toBeFalse();
    $this->assertGuest();
})->with(['/app/sign-in/code', '/console/sign-in/verify', '/admin/sign-in/second-step', '/sign-out', '/app/pin/forgot/code']);

it('renews the session id at sign-in, so a planted id never becomes a signed-in session (fixation, decision 27)', function (): void {
    $user = FlowsFixtures::patient();
    $cookie = (string) config('session.cookie');
    $planted = str_repeat('a', 40);
    $this->withCookie($cookie, $planted);

    $before = $this->post('/app/sign-in/code', ['phone' => (string) $user->phone_enc]);
    $this->post('/app/sign-in/verify', ['code' => FlowsFixtures::code((string) $user->phone_enc)]);
    $signedIn = $this->post('/app/sign-in/second-step', ['pin' => FlowsFixtures::PIN])->assertRedirect('/app');

    expect($before->getCookie($cookie)?->getValue())->toBe($planted)
        ->and($signedIn->getCookie($cookie)?->getValue())->not->toBe($planted);
    $this->assertAuthenticatedAs($user);
});

it('leaves no sign-in progress (phone, ticket, step) in the session once signed in', function (): void {
    $user = FlowsFixtures::patient();

    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');

    foreach (WebSignIn::PROGRESS_KEYS as $key) {
        expect(session()->has($key))->toBeFalse("{$key} left in the session");
    }
});

it('signs a patient out after sessions.patient_web_idle_minutes without a counted request (decision 27)', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $minutes = app(SettingsService::class)->int('sessions.patient_web_idle_minutes');

    $this->clock->advance('PT'.($minutes - 1).'M');
    $this->get('/app')->assertOk();
    $this->clock->advance('PT'.($minutes - 1).'M');
    $this->get('/app')->assertOk();
    $this->clock->advance('PT'.$minutes.'M');
    $this->get('/app')->assertRedirect('/app/sign-in');

    $this->assertGuest();
    expect(session(WebSignIn::NOTICE))->toBe('signed_out_idle')
        ->and(DeviceSession::query()->where('user_id', $user->id)->value('ended_at'))->not->toBeNull();
});

it('a prefetch, a poll or an asset request never keeps a session alive (decision 27)', function (array $headers): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $minutes = app(SettingsService::class)->int('sessions.patient_web_idle_minutes');

    $this->clock->advance('PT'.($minutes - 1).'M');
    $this->get('/app', $headers)->assertOk();
    $this->clock->advance('PT2M');

    $this->get('/app')->assertRedirect('/app/sign-in');
})->with([
    'prefetch' => [['Purpose' => 'prefetch']],
    'sec-purpose' => [['Sec-Purpose' => 'prefetch;prerender']],
    'poll' => [['X-Dorodi-Poll' => '1']],
]);

it('keepalive counts as activity and answers 204 to a JSON call', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $minutes = app(SettingsService::class)->int('sessions.patient_web_idle_minutes');

    $this->clock->advance('PT'.($minutes - 1).'M');
    $this->postJson('/session/keepalive')->assertNoContent();
    $this->clock->advance('PT'.($minutes - 1).'M');

    $this->get('/app')->assertOk();
});

it('counts a keepalive only for the person the page belongs to, and ends nobody (one browser, two tabs)', function (?string $who, bool $isInertia, bool $counts): void {
    $user = FlowsFixtures::patient();
    $named = ['same' => $user->id, 'other' => FlowsFixtures::patient()->id][$who] ?? null;
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $before = session(SignInFlow::SESSION_LAST_ACTIVITY);
    $this->clock->advance('PT5M');

    $body = $named === null ? [] : ['user' => $named];
    $answer = $isInertia
        ? $this->post('/session/keepalive', $body, ['X-Inertia' => 'true'])
        : $this->postJson('/session/keepalive', $body);

    expect($before)->toBeInt()
        ->and(session(SignInFlow::SESSION_LAST_ACTIVITY))->toBe($counts ? $before + 300 : $before);
    if ($counts) {
        $answer->assertStatus($isInertia ? 303 : 204);
    } else {
        $answer->assertStatus(409)->assertJsonPath('code', 'other_account');
    }

    // Whoever is signed in stays so.
    expect(auth()->id())->toBe($user->id)
        ->and(DeviceSession::query()->where('user_id', $user->id)->value('ended_at'))->toBeNull();
    $this->get('/app')->assertOk();
})->with([
    'the same person' => ['same', false, true],
    'the same person, by the button' => ['same', true, true],
    'another person' => ['other', false, false],
    'another person, by the button' => ['other', true, false],
    'nobody named' => [null, false, true],
    'nobody named, by the button' => [null, true, true],
]);

it('takes the name of a person for the keepalive only: any other request counts as before', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $before = session(SignInFlow::SESSION_LAST_ACTIVITY);
    $this->clock->advance('PT5M');

    $this->get('/app?user='.FlowsFixtures::patient()->id)->assertOk();

    expect(session(SignInFlow::SESSION_LAST_ACTIVITY))->toBe($before + 300);
});

it('tells a page how long the session has left, and that question is no activity (plan-WP-23 decision 1)', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $minutes = app(SettingsService::class)->int('sessions.patient_web_idle_minutes');
    $ask = fn (string $of): TestResponse => $this->postJson('/session/keepalive', ['user' => $of], ['X-Dorodi-Poll' => '1']);

    $this->clock->advance('PT'.($minutes - 1).'M');
    $ask($user->id)->assertOk()->assertExactJson(['secondsLeft' => 60]);
    // Another person has signed in in this browser meanwhile: for the page of the first one it is over.
    $ask(FlowsFixtures::patient()->id)->assertOk()->assertExactJson(['secondsLeft' => 0]);
    $this->postJson('/session/keepalive', [], ['X-Dorodi-Poll' => '1'])->assertOk()->assertExactJson(['secondsLeft' => 0]);

    $this->clock->advance('PT1M');
    $ask($user->id)->assertRedirect('/app/sign-in');
    $this->assertGuest();
    expect(DeviceSession::query()->where('user_id', $user->id)->value('ended_at'))->not->toBeNull();
});

it('a request on its way while the session ends leaves no usable session, though it writes its own copy back', function (): void {
    $user = FlowsFixtures::patient();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    $minutes = app(SettingsService::class)->int('sessions.patient_web_idle_minutes');
    $this->get('/app')->assertOk();
    $copy = session()->all();

    $this->clock->advance('PT'.$minutes.'M');
    $this->postJson('/session/keepalive', ['user' => $user->id], ['X-Dorodi-Poll' => '1'])->assertRedirect('/app/sign-in');
    $this->assertGuest();

    // The slow request had read the session before the end and had counted as activity a moment ago.
    auth()->forgetGuards();
    $this->withSession([...$copy, SignInFlow::SESSION_LAST_ACTIVITY => $this->clock->now()->getTimestamp()]);
    expect(auth()->id())->toBe($user->id);

    $this->get('/app')->assertRedirect('/app/sign-in');
    $this->assertGuest();
});

it('staff idle time is the smallest sessions.staff_idle_minutes of the roles held (decision 27)', function (): void {
    $user = FlowsFixtures::login(['OPS', 'FIN']);
    $settings = app(SettingsService::class);
    $settings->asSystem()->set('sessions.staff_idle_minutes', 10, SettingScope::role((string) Role::query()->where('code', 'FIN')->value('id')), 'test');
    $limits = app(IdleLimits::class);

    expect($limits->minutes($user, Surface::Admin))->toBe(10)
        ->and($limits->minutes(FlowsFixtures::login(['OPS']), Surface::Admin))->toBe($settings->int('sessions.staff_idle_minutes'))
        ->and($limits->minutes(FlowsFixtures::patient(), Surface::PatientWeb))->toBe($settings->int('sessions.patient_web_idle_minutes'));

    FlowsFixtures::webSignIn($user, 'admin')->assertRedirect('/admin');
    $this->clock->advance('PT10M');
    $this->get('/admin')->assertRedirect('/admin/sign-in');
});

it('shares sessionTimeout with the signed-in pages and null with guests (decision 27)', function (): void {
    $this->get('/app/sign-in')->assertInertia(fn ($page) => $page->where('sessionTimeout', null));

    FlowsFixtures::webSignIn(FlowsFixtures::patient(), 'app');

    $this->get('/app')->assertInertia(fn ($page) => $page
        ->where('sessionTimeout.idleMinutes', app(SettingsService::class)->int('sessions.patient_web_idle_minutes'))
        ->where('sessionTimeout.warnBeforeSeconds', 120)
        ->where('sessionTimeout.keepaliveUrl', '/session/keepalive')
        ->where('sessionTimeout.signOutUrl', '/sign-out'));
});

it('a signed-in user opening another surface gets 403 wrong_surface, and the own sign-in page sends them home', function (): void {
    FlowsFixtures::webSignIn(FlowsFixtures::patient(), 'app')->assertRedirect('/app');

    $this->getJson('/admin')->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    $this->get('/app/sign-in')->assertRedirect('/app');
});

it('a code entered on another surface signs the first account out first (decision 6)', function (): void {
    $patient = FlowsFixtures::patient();
    $staff = FlowsFixtures::login(['OPS']);
    FlowsFixtures::webSignIn($patient, 'app')->assertRedirect('/app');

    $this->post('/admin/sign-in/code', ['phone' => (string) $staff->phone_enc]);
    $this->post('/admin/sign-in/verify', ['code' => FlowsFixtures::code((string) $staff->phone_enc)]);

    expect(auth()->id())->not->toBe($patient->id)
        ->and(DeviceSession::query()->where('user_id', $patient->id)->value('ended_at'))->not->toBeNull();
});

it('every sign-in page is no-store and its history is encrypted (R20)', function (string $url): void {
    $answer = $this->get($url)->assertOk();

    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
    expect($answer->viewData('page')['encryptHistory'] ?? null)->toBeTrue();
})->with(['/app/sign-in', '/console/sign-in', '/admin/sign-in', '/app/pin/forgot']);

it('sign-out is POST only and ends the session (R20)', function (): void {
    FlowsFixtures::webSignIn(FlowsFixtures::patient(), 'app');

    $this->get('/sign-out')->assertStatus(405);
    $this->post('/sign-out')->assertRedirect('/app/sign-in');
    $this->assertGuest();
    $this->get('/app')->assertRedirect();
});
