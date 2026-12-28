<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;

// Verifier round 2, N3 (plan-WP-07 decision 33, FR-ACC-08, B-N3). The re-consent gate is DENY BY DEFAULT: every
// signed-in route a patient account can reach, web and API, carries `consent-current`, except the routes of ONE
// explicit list below. A route added later without the gate fails this file. plan-WP-08 (decision 24) extends the
// two lists with its own routes; nothing else may.

/**
 * Signed-in routes that stay open while a new required text waits, each with its reason ("METHOD uri").
 * They let the person read and accept the text, leave, or shut out a device: nothing here reads or changes health
 * or account data other than sessions.
 */
const CONSENT_GATE_OPEN = [
    'GET app/consent/renew' => 'the page that shows the new text',
    'POST app/consent/renew' => 'accept or decline the new text',
    'POST sign-out' => 'leaving is always allowed',
    'POST session/keepalive' => 'keeps the session alive while the text is read; reads and changes nothing else',
    'POST step-up' => 'the PIN check itself; needed to sign a stolen device out; opens no data (plan-WP-08 decision 24)',
    'GET app/settings/devices' => 'see where the account is signed in (a stolen device must be removable at once)',
    'DELETE app/settings/devices/{device}' => 'sign one device out',
    'POST app/settings/devices/sign-out-others' => 'sign every other device out',
    'POST api/v1/auth/logout' => 'leaving is always allowed',
    'POST api/v1/me/step-up' => 'the PIN check itself (as on the web)',
    'GET api/v1/me/devices' => 'see where the account is signed in',
    'DELETE api/v1/me/devices/{device}' => 'sign one device out',
    // WP-08 group C (consent, plan-WP-08 decision 24): what stays reachable while the required consent is not current.
    'POST app/people/{person}/consents/{key}/withdraw' => 'withdrawing a tick is a right at any time (spec/03 9.3)',
    'POST api/v1/me/consents/{consent}/withdraw' => 'as on the web, the own person',
    'POST api/v1/profiles/{person}/consents/{consent}/withdraw' => 'as on the web, a dependant',
    'PUT app/people/{person}/ai-listening' => 'turning AI listening off is a right at any time (CR-07)',
    'PUT api/v1/profiles/{person}/ai-listening' => 'as on the web',
    'GET app/people/{person}/consents' => 'read what was agreed to, and withdraw from there',
    'GET app/consent-texts/{doc}' => 'read a text named in the consent history',
    'GET api/v1/me/consents' => 'as on the web, the own person',
    'GET api/v1/profiles/{person}/consents' => 'as on the web, a dependant',
    'GET app/people/{person}/consents/renew' => 'the page that shows the new text for a dependant',
    'POST app/people/{person}/consents/renew' => 'accept the new text for a dependant',
    'POST api/v1/me/consents' => 'accept the new text on the app: the only way out of the gate there',
    'POST api/v1/profiles/{person}/consents' => 'as on the web, a dependant',
    // WP-08 group D1 (rights), plan-WP-08 decision 24: the data rights stay reachable after a tick-1 withdrawal.
    'GET app/account/data-rights' => 'My data rights: the page the re-consent page links to',
    'POST app/people/{person}/data-requests' => 'ask for an export, a correction or a deletion',
    'POST app/data-requests/{req}/cancel' => 'stop a request, a deletion above all',
    'POST app/data-requests/{req}/keep' => 'keep the record of a child (as a cancel: protecting a child is never blocked, decision 51)',
    'POST api/v1/data-requests/{req}/keep' => 'as on the web',
    'POST api/v1/me/data-requests' => 'ask for an export, a correction or a deletion (own person)',
    'GET api/v1/me/data-requests' => 'the own requests',
    'POST api/v1/profiles/{person}/data-requests' => 'ask for a dependant',
    'GET api/v1/profiles/{person}/data-requests' => 'the requests of a dependant',
    'POST api/v1/me/data-requests/{req}/cancel' => 'stop a request, a deletion above all',
    'GET app/data-requests/{req}/download' => 'take the export home',
    'GET api/v1/me/data-requests/{req}/download' => 'take the export home',
    // WP-08 group D2 (decision 37): the owner stops a take-over of the account; it changes nothing else.
    'POST app/phone-moves/{move}/object' => 'stop a move of the account to another number (plan-WP-08 decision 24)',
    'POST api/v1/me/phone-change-requests/{move}/object' => 'stop a move of the account to another number (as on the web)',
];

/** Signed-in routes no patient account can pass, so the patient gate has nothing to hold there. */
function consentGateStaffOnly(RoutingRoute $route, array $middleware): ?string
{
    return match (true) {
        in_array('surface:console', $middleware, true) => 'console surface: a patient account is refused by `surface`',
        in_array('surface:admin', $middleware, true) => 'admin surface: a patient account is refused by `surface`',
        str_starts_with($route->uri(), 'horizon') => 'Horizon: its own gate (viewHorizon), a staff tool',
        default => null,
    };
}

/** @return array<string, list<string>> "METHOD uri" => middleware as written, for every route that needs a signed-in user */
function consentGateSignedInRoutes(): array
{
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $middleware = array_values(array_filter($route->gatherMiddleware(), is_string(...)));
        $signedIn = array_filter($middleware, fn (string $name): bool => preg_match('/^auth(:|$)/', $name) === 1 || str_ends_with($name, '\\Authenticate')
            || str_contains($name, '\\Authenticate:'));
        if ($signedIn === [] || consentGateStaffOnly($route, $middleware) !== null) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $found["{$method} {$route->uri()}"] = $middleware;
        }
    }
    ksort($found);

    return $found;
}

/**
 * A patient signed in on the web ('web': a session) or on the app ('app': a bearer token), for whom a new required
 * text was published after the sign-in. One side per test: with a web session in the same test process an API call
 * would be read as a session call and refused before the gate (R8, bearer tokens only).
 *
 * @return array{0: User, 1: array<string, string>, 2: int, 3: string|null} the user, the API headers, the new version, the app device
 */
function consentGateDuePatient(string $side): array
{
    $user = FlowsFixtures::patient();
    [$token, $deviceId] = [null, null];
    if ($side === 'web') {
        FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app');
    } else {
        [$token, $deviceId] = FlowsFixtures::appToken($user);
    }
    $version = AccountsFlowsFixtures::publishNewVersion();
    $user->forceFill(['consent_check_due' => true])->save();
    // A fresh step-up on every device: the gate must hold even then.
    DB::table('device_sessions')->where('user_id', $user->id)->update(['step_up_at' => test()->clock->now()]);
    app('auth')->forgetGuards();
    expect(app(ConsentStatus::class)->isCurrent($user->refresh()))->toBeFalse();

    return [$user, $token === null ? [] : ['Authorization' => "Bearer {$token}"], $version, $deviceId];
}

/** A page of $user asks for its live line, at the real driver: it signs the answer here and calls nobody. */
function consentGateLiveLine(User $user): TestResponse
{
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test']);
    Broadcast::purge('reverb');
    require base_path('routes/channels.php');

    return test()->post('/broadcasting/auth', ['channel_name' => 'private-users.'.$user->id, 'socket_id' => '1234.5678'], ['Accept' => 'application/json']);
}

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

it('every signed-in route a patient can reach carries the consent gate, except the listed ones (real route list)', function (): void {
    $routes = consentGateSignedInRoutes();
    $withoutGate = array_keys(array_filter($routes, fn (array $middleware): bool => ! in_array('consent-current', $middleware, true)));

    expect($routes)->not->toBe([])
        // Deny by default: a signed-in route without the gate must be on the list, and the list holds nothing else.
        ->and($withoutGate)->toEqualCanonicalizing(array_keys(CONSENT_GATE_OPEN));

    foreach (CONSENT_GATE_OPEN as $route => $reason) {
        expect($reason)->not->toBe('', $route);
    }
});

it('the gate runs after the sign-in check on every route that carries it, and before the permission check', function (): void {
    foreach (consentGateSignedInRoutes() as $route => $middleware) {
        $gate = array_search('consent-current', $middleware, true);
        if ($gate === false) {
            continue;
        }
        $auth = array_key_first(array_filter($middleware, fn (string $name): bool => preg_match('/^auth(:|$)/', $name) === 1));
        $can = array_key_first(array_filter($middleware, fn (string $name): bool => str_starts_with($name, 'can:')));
        expect($auth)->not->toBeNull($route)
            ->and($gate)->toBeGreaterThan($auth, $route);
        if ($can !== null) {
            expect($gate)->toBeLessThan($can, $route);
        }
    }
});

it('the wanted routes exist: the three the verifier used, and the rest of the patient security routes', function (): void {
    $routes = consentGateSignedInRoutes();

    foreach (['PUT api/v1/me/pin', 'POST api/v1/me/phone-change', 'POST app/settings/phone', 'POST api/v1/me/phone-change/{change}/confirm',
        'POST app/settings/phone/cancel', 'POST app/settings/phone/{change}/confirm', 'GET api/v1/me/permissions', 'GET api/v1/me/two-factor',
        'POST api/v1/me/two-factor/enable', 'POST api/v1/me/two-factor/disable', 'PUT app/settings/pin', 'GET app', 'GET app/settings/security',
        'POST api/v1/admin/users/{user}/lock'] as $gated) {
        expect($routes[$gated] ?? [])->toContain('consent-current');
    }
});

it('the app (API) refuses a patient who has not accepted the new text: 403 consent_required and nothing changes', function (string $method, string $uri, array $body): void {
    [$user, $auth] = consentGateDuePatient('app');
    $before = [$user->pin_hash, $user->phone_enc, DB::table('phone_change_requests')->count(), DB::table('otp_codes')->count()];

    $this->json($method, $uri, $body, $auth)->assertStatus(403)->assertJsonPath('code', 'consent_required')
        ->assertHeader('Content-Type', 'application/problem+json');

    $user->refresh();
    expect([$user->pin_hash, $user->phone_enc, DB::table('phone_change_requests')->count(), DB::table('otp_codes')->count()])->toBe($before);
})->with([
    'PIN change' => ['PUT', '/api/v1/me/pin', ['current_pin' => FlowsFixtures::PIN, 'pin' => '482915', 'pin_confirmation' => '482915']],
    'phone move start' => ['POST', '/api/v1/me/phone-change', ['phone' => '+8801712345678']],
    'phone move confirm' => ['POST', '/api/v1/me/phone-change/01900000-0000-7000-8000-000000000000/confirm', ['ticket' => str_repeat('a', 43), 'old_code' => '123456', 'new_code' => '123456']],
    'permissions' => ['GET', '/api/v1/me/permissions', []],
    'two-step state' => ['GET', '/api/v1/me/two-factor', []],
    'two-step off' => ['POST', '/api/v1/me/two-factor/disable', []],
]);

it('the web sends the same patient to the renew page from every gated route, and nothing changes', function (string $method, string $uri, array $body): void {
    [$user] = consentGateDuePatient('web');
    $before = [$user->pin_hash, $user->phone_enc, DB::table('phone_change_requests')->count(), DB::table('otp_codes')->count()];

    $this->call($method, $uri, $body)->assertStatus(303)->assertRedirect('/app/consent/renew');

    $user->refresh();
    expect([$user->pin_hash, $user->phone_enc, DB::table('phone_change_requests')->count(), DB::table('otp_codes')->count()])->toBe($before)
        ->and(session('phone_change'))->toBeNull();
})->with([
    'phone move start' => ['POST', '/app/settings/phone', ['phone' => '+8801712345678']],
    'phone move cancel' => ['POST', '/app/settings/phone/cancel', []],
    'phone move confirm' => ['POST', '/app/settings/phone/01900000-0000-7000-8000-000000000000/confirm', ['old_code' => '123456', 'new_code' => '123456']],
    'PIN change' => ['PUT', '/app/settings/pin', ['current_pin' => FlowsFixtures::PIN, 'pin' => '482915', 'pin_confirmation' => '482915']],
    'home' => ['GET', '/app', []],
    'security page' => ['GET', '/app/settings/security', []],
]);

it('the listed web routes stay open for that patient: read the text, see and sign out devices, check the PIN, leave', function (): void {
    [$user] = consentGateDuePatient('web');

    $this->get('/app/consent/renew')->assertOk();
    $this->get('/app/settings/devices')->assertOk();
    $this->post('/session/keepalive')->assertSuccessful();
    $this->postJson('/step-up', ['pin' => FlowsFixtures::PIN])->assertSuccessful();
    $this->post('/app/settings/devices/sign-out-others')->assertRedirect();
    $this->post('/sign-out')->assertRedirect();

    $this->assertGuest();
    expect(app(ConsentStatus::class)->isCurrent($user->refresh()))->toBeFalse();
});

it('the listed app (API) routes stay open for that patient: see devices, check the PIN, leave', function (): void {
    [$user, $auth, , $deviceId] = consentGateDuePatient('app');

    $this->getJson('/api/v1/me/devices', $auth)->assertOk();
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/me/step-up', ['pin' => FlowsFixtures::PIN], $auth)->assertSuccessful();
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/logout', [], $auth)->assertSuccessful();

    expect(FlowsFixtures::tokens($deviceId))->toBe(0)
        ->and(app(ConsentStatus::class)->isCurrent($user->refresh()))->toBeFalse();
});

it('accepting the new text opens the gated routes again', function (): void {
    [$user, , $version] = consentGateDuePatient('web');

    $this->post('/app/consent/renew', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'])->assertRedirect();

    expect($user->refresh()->consent_check_due)->toBeFalse();
    $this->get('/app/settings/security')->assertOk();
    $this->get('/app')->assertOk();
});

it('refuses the live line in plain words, not with a page, until the new text is accepted; then the same login gets it', function (): void {
    [$user, , $version] = consentGateDuePatient('web');

    consentGateLiveLine($user)->assertStatus(403)->assertJsonPath('code', 'consent_required')->assertHeader('Content-Type', 'application/problem+json')->assertHeaderMissing('Location');

    $this->post('/app/consent/renew', ['ticks' => ['signup_required' => true], 'versions' => ['signup_required' => $version], 'shownLocale' => 'bn'])->assertRedirect();
    expect((string) consentGateLiveLine($user->refresh())->assertOk()->json('auth'))->toStartWith('test-key:');
});

it('gives staff and doctors their live line, whatever text waits for the patients', function (string $role, string $kind): void {
    $user = AccessFixtures::staff([$role], null, $kind);
    AccountsFlowsFixtures::publishNewVersion();
    $user->forceFill(['consent_check_due' => true])->save();
    AccessFixtures::signIn($user);

    expect((string) consentGateLiveLine($user)->assertOk()->json('auth'))->toStartWith('test-key:');
    // The line of somebody else stays shut.
    $this->post('/broadcasting/auth', ['channel_name' => 'private-users.'.FlowsFixtures::patient()->id, 'socket_id' => '1234.5678'], ['Accept' => 'application/json'])->assertForbidden();
})->with(['operations' => ['OPS', 'staff'], 'a doctor' => ['DOC', 'doctor']]);

it('holds nobody else: a patient whose consent is current and a staff account pass', function (): void {
    $patient = FlowsFixtures::patient();
    [$token] = FlowsFixtures::appToken($patient);
    $this->getJson('/api/v1/me/two-factor', ['Authorization' => "Bearer {$token}"])->assertOk();

    // A staff account is never held by the patient gate, even with the flag set by mistake.
    $doctor = FlowsFixtures::login(['DOC'], 'totp');
    $doctor->forceFill(['consent_check_due' => true])->save();
    AccountsFlowsFixtures::publishNewVersion();
    [$doctorToken] = FlowsFixtures::appToken($doctor, Surface::DoctorApp);
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/me/two-factor', ['Authorization' => "Bearer {$doctorToken}"])->assertOk();
    expect($doctor)->toBeInstanceOf(User::class);
});
