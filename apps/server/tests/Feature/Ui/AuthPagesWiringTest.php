<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Http\Dev\DevMessageRoutes;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AuthPagesContract;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * plan-WP-07 step 4 "wire E's pages to C's controllers": every WP-07 Inertia page requested through its REAL route,
 * in the state that shows it, and checked against the props contract resources/js/types/auth-pages.d.ts (the arbiter):
 * the component name, the page file under resources/js/pages, and the prop keys of the page type and of every nested
 * object the contract spells out (actions, problem, accounts, documents, devices, twoStep, totp, rows, ...). Shared
 * props (SharedPropsTest pins that set) are left out.
 */

// `stepUp` and `problem` are shared since plan-WP-09 step 4 (lead change L-1); a page type that names `problem` itself
// keeps it as its own prop (Inertia lets the page prop win).
const WIRING_SHARED_PROPS = ['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson'];

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/**
 * Assert the answer is the page $component and its own props match $type of the contract. Returns those props.
 *
 * @return array<string, mixed>
 */
function wiringPage(TestResponse $response, string $component, string $type): array
{
    $response->assertOk();
    $props = [];
    $response->assertInertia(function (AssertableInertia $page) use ($component, &$props): void {
        $page->component($component);
        $props = $page->toArray()['props'];
    });

    expect(is_file(resource_path("js/pages/{$component}.tsx")))->toBeTrue("no page file for {$component}");
    $shared = array_filter(WIRING_SHARED_PROPS, fn (string $key): bool => ! AuthPagesContract::declares($type, $key));
    $own = array_diff_key($props, array_flip($shared));
    expect(AuthPagesContract::mismatches($type, $own))->toBe([]);

    return $own;
}

/** Forget the signed-in user between two requests of one test, as a new browser would be. */
function wiringForget(): void
{
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    test()->flushSession();
}

it('the contract reader sees every page type and rejects a missing or an extra key', function (): void {
    expect(AuthPagesContract::mismatches('FreezePageProps', ['state' => 'done', 'actions' => ['confirm' => null, 'home' => '/']]))->toBe([])
        ->and(AuthPagesContract::mismatches('FreezePageProps', ['state' => 'done', 'actions' => ['home' => '/'], 'extra' => 1]))
        ->toBe(['FreezePageProps.actions: missing confirm', 'FreezePageProps: extra extra'])
        ->and(AuthPagesContract::mismatches('SecurityPageProps', [
            'surface' => 'admin', 'phoneMasked' => 'x', 'stepUpMinutes' => 5, 'recoveryCodes' => null, 'totpEnrolment' => null, 'problem' => null,
            'devices' => [['id' => 'a']], 'twoStep' => ['enabled' => true],
            'actions' => [],
        ]))->toContain('SecurityPageProps.devices[0]: missing name', 'SecurityPageProps.twoStep: missing method', 'SecurityPageProps.actions: missing stepUp')
        ->not->toContain('SecurityPageProps: missing phoneChange');
});

it('the guest sign-in page of each surface, phone step', function (string $prefix, string $folder, string $surface): void {
    $props = wiringPage($this->get("/{$prefix}/sign-in"), "{$folder}/auth/sign-in", 'SignInPageProps');

    expect($props['surface'])->toBe($surface)->and($props['step'])->toBe('phone');
})->with([
    ['app', 'patient', 'patient_web'],
    ['console', 'console', 'console'],
    ['admin', 'admin', 'admin'],
]);

it('the sign-in page on the code step, with a problem after a wrong code', function (): void {
    $user = FlowsFixtures::patient();
    $this->post('/app/sign-in/code', ['phone' => (string) $user->phone_enc])->assertRedirect('/app/sign-in');
    // An Inertia form post, as the page sends it: the refusal comes back as the page's problem.
    $this->withHeader('X-Inertia', 'true')
        ->post('/app/sign-in/verify', ['code' => FlowsFixtures::code((string) $user->phone_enc) === '000000' ? '111111' : '000000'])
        ->assertRedirect();
    $this->flushHeaders();

    $props = wiringPage($this->get('/app/sign-in'), 'patient/auth/sign-in', 'SignInPageProps');

    expect($props['step'])->toBe('code')
        ->and($props['problem'])->not->toBeNull()
        ->and($props['phoneMasked'])->toEndWith(substr((string) $user->phone_enc, -3))
        ->and($props['phoneMasked'])->not->toContain(substr((string) $user->phone_enc, -6, 3));
});

it('the admin sign-in page on the choose-account step (R24)', function (): void {
    $phone = FlowsFixtures::phone();
    FlowsFixtures::login(['OPS'], phone: $phone);
    FlowsFixtures::login(['PU'], phone: $phone);
    $this->post('/admin/sign-in/code', ['phone' => $phone]);
    $this->post('/admin/sign-in/verify', ['code' => FlowsFixtures::code($phone)])->assertRedirect('/admin/sign-in');

    $props = wiringPage($this->get('/admin/sign-in'), 'admin/auth/sign-in', 'SignInPageProps');

    expect($props['step'])->toBe('choose_account')->and($props['accounts'])->toHaveCount(2);
});

it('the second-step page of each surface', function (string $prefix, string $role, string $method): void {
    $user = FlowsFixtures::login([$role], method: $method);
    if ($role === 'PAT') {
        FlowsFixtures::consent($user, FlowsFixtures::person($user));
    }
    FlowsFixtures::webSignIn($user, $prefix, pin: null)->assertRedirect("/{$prefix}/sign-in/second-step");

    $props = wiringPage($this->get("/{$prefix}/sign-in/second-step"), wiringFolder($prefix).'/auth/second-step', 'SecondStepPageProps');

    expect($props['method'])->toBe($method)->and($props['state'])->toBe('ready');
})->with([
    'patient, PIN' => ['app', 'PAT', 'pin'],
    'doctor, PIN' => ['console', 'DOC', 'pin'],
    'staff, PIN' => ['admin', 'OPS', 'pin'],
    'staff, authenticator' => ['admin', 'OPS', 'totp'],
]);

function wiringFolder(string $prefix): string
{
    return $prefix === 'app' ? 'patient' : $prefix;
}

it('the forgot-PIN page on each step', function (): void {
    $user = FlowsFixtures::patient();
    $phone = (string) $user->phone_enc;

    expect(wiringPage($this->get('/app/pin/forgot'), 'patient/auth/forgot-pin', 'ForgotPinPageProps')['step'])->toBe('phone');

    $this->post('/app/pin/forgot/code', ['phone' => $phone])->assertRedirect('/app/pin/forgot');
    expect(wiringPage($this->get('/app/pin/forgot'), 'patient/auth/forgot-pin', 'ForgotPinPageProps')['step'])->toBe('code');

    $this->post('/app/pin/forgot/verify', ['code' => FlowsFixtures::code($phone)])->assertRedirect('/app/pin/forgot');
    expect(wiringPage($this->get('/app/pin/forgot'), 'patient/auth/forgot-pin', 'ForgotPinPageProps')['step'])->toBe('new_pin');
});

it('the sign-up consent and details pages (WB-15)', function (): void {
    $phone = FlowsFixtures::phone();
    $this->post('/app/sign-in/code', ['phone' => $phone]);
    $this->post('/app/sign-in/verify', ['code' => FlowsFixtures::code($phone)])->assertRedirect('/app/sign-up/consent');

    $consent = wiringPage($this->get('/app/sign-up/consent'), 'patient/auth/sign-up-consent', 'SignUpConsentPageProps');
    expect($consent['documents'])->not->toBe([]);

    $this->post('/app/sign-up/consent', ['ticks' => ['signup_required' => true, 'signup_optional' => false], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn'])
        ->assertRedirect('/app/sign-up/details');
    $details = wiringPage($this->get('/app/sign-up/details'), 'patient/auth/sign-up-details', 'SignUpDetailsPageProps');
    expect($details['districts'])->not->toBe([])->and($details['upazilas'])->not->toBe([]);
});

it('the set-PIN gate page on the console and the admin panel (R7)', function (string $prefix, string $role): void {
    $user = FlowsFixtures::login([$role]);
    $user->forceFill(['pin_hash' => null])->save();
    UserTwoFactor::query()->where('user_id', $user->id)
        ->update(['enrol_until' => CarbonImmutable::now()->addHour(), 'enrol_opened_by' => FactorsFixtures::user(['ADM'])->id]);
    FlowsFixtures::webSignIn($user, $prefix, pin: null)->assertRedirect("/{$prefix}/sign-in/gates/set-pin");

    expect(wiringPage($this->get("/{$prefix}/sign-in/gates/set-pin"), "{$prefix}/auth/set-pin", 'SetPinPageProps')['surface'])->toBe($prefix);
})->with([['console', 'DOC'], ['admin', 'OPS']]);

it('the enrol gate page on the admin panel, with the PIN default and with an authenticator enrolment open', function (): void {
    $user = FlowsFixtures::login(['OPS']);
    UserTwoFactor::query()->where('user_id', $user->id)->delete();
    FlowsFixtures::webSignIn($user, 'admin')->assertRedirect('/admin/sign-in/gates/enrol');

    expect(wiringPage($this->get('/admin/sign-in/gates/enrol'), 'admin/auth/enrol', 'EnrolPageProps')['totp'])->toBeNull();

    // Decision 15: a staff account with no second step yet may pick the authenticator app at this gate. Starting the
    // enrolment must keep the gate open (the page shows the secret), and one right code finishes the sign-in.
    $this->post('/admin/sign-in/gates/enrol', ['method' => 'totp'])->assertRedirect('/admin/sign-in/gates/enrol');
    $props = wiringPage($this->get('/admin/sign-in/gates/enrol'), 'admin/auth/enrol', 'EnrolPageProps');
    expect($props['totp'])->toBeArray();

    $secret = (string) UserTwoFactor::query()->where('user_id', $user->id)->first()?->pending_secret_enc;
    $this->post('/admin/sign-in/gates/enrol', ['method' => 'totp', 'code' => FactorsFixtures::totpCode(0, $secret)])
        ->assertRedirect('/admin/settings/security');
    $this->assertAuthenticatedAs($user);
    expect(UserTwoFactor::query()->where('user_id', $user->id)->value('method'))->toBe('totp');
});

it('the enrol gate page on the console for a doctor whose role the admin list no longer lets switch off (R11)', function (): void {
    DB::table('setting_definitions')->where('key', 'two_step.roles_may_disable')->update(['default_value' => json_encode(['PAT', 'FAD', 'DUT'])]);
    app(SettingsService::class)->forget(['two_step.roles_may_disable']);
    $user = FlowsFixtures::login(['DOC'], twoStepOn: false);
    FlowsFixtures::webSignIn($user, 'console')->assertRedirect('/console/sign-in/gates/enrol');

    expect(wiringPage($this->get('/console/sign-in/gates/enrol'), 'admin/auth/enrol', 'EnrolPageProps')['surface'])->toBe('console');
});

it('the consent gate at sign-in and the renew page when signed in (FR-ACC-08)', function (): void {
    $user = FlowsFixtures::patient();
    AccountsFlowsFixtures::publishNewVersion();
    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app/sign-in/gates/consent');
    $gate = wiringPage($this->get('/app/sign-in/gates/consent'), 'patient/auth/renew-consent', 'RenewConsentPageProps');
    expect($gate['documents'])->not->toBe([]);

    wiringForget();
    $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::PatientWeb));
    wiringPage($this->get('/app/consent/renew'), 'patient/auth/renew-consent', 'RenewConsentPageProps');
});

it('the home and the security pages of each surface, signed in through the real flow', function (string $prefix, string $role, string $type): void {
    $user = $role === 'PAT' ? FlowsFixtures::patient() : FlowsFixtures::login([$role]);
    FlowsFixtures::webSignIn($user, $prefix)->assertRedirect("/{$prefix}");
    $folder = wiringFolder($prefix);

    wiringPage($this->get("/{$prefix}"), "{$folder}/home", $type);
    $security = wiringPage($this->get("/{$prefix}/settings/security"), "{$folder}/settings/security", 'SecurityPageProps');
    expect($security['devices'])->not->toBe([])
        ->and(array_keys($security['actions']['revokeDevice']))->toBe(array_column($security['devices'], 'id'));
    wiringPage($this->get("/{$prefix}/settings/devices"), "{$folder}/settings/security", 'SecurityPageProps');
})->with([
    ['app', 'PAT', 'PatientHomePageProps'],
    ['console', 'DOC', 'ConsoleHomePageProps'],
    ['admin', 'OPS', 'AdminHomePageProps'],
]);

it('the security page with the shown-once parts: recovery codes, an authenticator enrolment, an open phone move', function (): void {
    $user = FlowsFixtures::login(['OPS']);
    FlowsFixtures::webSignIn($user, 'admin')->assertRedirect('/admin');
    $new = FlowsFixtures::phone();

    $props = wiringPage($this->withSession([
        'security.recovery_codes' => ['AAAA-BBBB', 'CCCC-DDDD'],
        'security.totp' => ['secret' => 'JBSWY3DPEHPK3PXPJBSWY3DP', 'qr' => 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4='],
        'phone_change' => ['id' => (string) Str::uuid7(), 'old' => '*******678', 'new' => '*******'.substr($new, -3)],
    ])->get('/admin/settings/security'), 'admin/settings/security', 'SecurityPageProps');

    expect($props['recoveryCodes'])->toHaveCount(2)
        ->and($props['totpEnrolment'])->toBeArray()
        ->and($props['phoneChange'])->toBeArray();
});

it('the freeze link page: confirm, done and invalid (R12)', function (): void {
    $user = FlowsFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'bn');
    app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), null);
    $token = (string) AccountsFlowsFixtures::freezeToken($old);

    expect(wiringPage($this->get("/freeze/{$token}"), 'website/freeze', 'FreezePageProps')['state'])->toBe('confirm')
        ->and(wiringPage($this->post("/freeze/{$token}"), 'website/freeze', 'FreezePageProps')['state'])->toBe('done')
        ->and(wiringPage($this->get('/freeze/'.strrev($token)), 'website/freeze', 'FreezePageProps')['state'])->toBe('invalid');
});

it('the developer message log page, on a developer PC in sample mode only (AD-61)', function (): void {
    // Before the environment turns local: there the CSRF check runs on a test request too.
    $this->post('/app/sign-in/code', ['phone' => FlowsFixtures::phone()])->assertRedirect('/app/sign-in');
    app()->detectEnvironment(fn (): string => 'local');
    config(['app.debug' => true, 'app.dev_messages' => true]);
    DB::table('setting_definitions')->where('key', 'system.sample_mode')->update(['default_value' => json_encode(true)]);
    app(SettingsService::class)->forget(['system.sample_mode']);
    DevMessageRoutes::registerIfEnabled();
    Route::getRoutes()->refreshNameLookups();
    Route::getRoutes()->refreshActionLookups();

    $props = wiringPage($this->get('/dev/messages'), 'dev/messages', 'MessageLogPageProps');

    expect($props['rows'])->not->toBe([]);
});
