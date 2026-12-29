<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Settings\SettingsService;
use App\Core\Ui\SharedUiProps;
use App\Models\User;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Tests\Support\FlowsFixtures;
use Tests\Support\SettingsFixtures;

// Until WP-05 seeds the setting definitions, the brand and the preferences use built-in defaults.
// A test that needs a stored value inserts the definition with that value as its default.
function uiPropsDefine(string $key, string $type, mixed $default): void
{
    DB::table('setting_definitions')->insert([
        'key' => $key, 'group' => explode('.', $key)[0], 'type' => $type,
        'default_value' => json_encode($default, JSON_THROW_ON_ERROR),
        'scope_types' => '{global}', 'edit_permission' => 'settings.edit', 'takes_effect' => 'now',
        'is_sensitive' => false, 'description_en' => 'WP-06 test',
    ]);
}

/** @return array<string, mixed> */
function uiPropsOf(TestResponse $response): array
{
    $page = $response->viewData('page');

    return $page['props'];
}

beforeEach(function (): void {
    // `/` is the website's redirect and carries no web group (plan-WP-10 decision 5): a page of the web group stands in.
    Route::middleware('web')->get('/_ui-test/page', fn () => Inertia::render('website/error'));
    Route::middleware('web')->get('/_ui-test/admin', fn () => Inertia::render('website/error'))->defaults('surface', 'admin');
});

it('shares exactly the allow-listed keys and nothing else', function (): void {
    $props = uiPropsOf($this->get('/_ui-test/page')->assertOk());

    // `name` and `sidebarOpen` left with the starter shell (plan-WP-09 decision 47).
    // `stepUp` and `problem` (lead change L-1, plan-WP-09 step 4) are null off the signed-in admin surface.
    expect(array_keys($props))->toEqualCanonicalizing(['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson'])
        ->and($props['stepUp'])->toBeNull()
        ->and($props['problem'])->toBeNull()
        // The person picked on the patient website (plan-WP-08 decision 2): null for a guest and everywhere else.
        ->and($props['pickedPerson'])->toBeNull()
        ->and(array_keys($props['prefs']))->toEqualCanonicalizing(['locale', 'locales', 'digits', 'number_grouping', 'large_text', 'low_data', 'theme'])
        ->and(array_keys($props['brand']))->toEqualCanonicalizing(['name_en', 'name_bn', 'name', 'logo_url', 'css_vars', 'version']);
});

it('shares only five user keys: no phone, PIN, email or secret (plan-WP-07 decision 34)', function (): void {
    $user = User::factory()->withPhone('+8801712345678')->create();
    UserRole::factory()->code('PAT')->create(['user_id' => $user->id]);

    $response = $this->actingAs($user)->get('/_ui-test/page')->assertOk();
    $props = uiPropsOf($response);

    expect(array_keys($props['auth']))->toEqualCanonicalizing(['user', 'permissions'])
        ->and(array_keys($props['auth']['user']))->toBe(['id', 'name', 'account_kind', 'roles', 'active_role'])
        ->and($props['auth']['user'])->toBe([
            'id' => $user->id, 'name' => '*******678', 'account_kind' => 'patient', 'roles' => ['PAT'], 'active_role' => 'PAT',
        ])
        ->and($props['auth']['permissions'])->toBe([])
        ->and($response->getContent())->not->toContain('8801712345678')
        ->and($response->getContent())->not->toContain((string) $user->email);
});

it('shares only active role codes, and the active role only while the user still holds it (AD-03)', function (): void {
    $staff = User::factory()->kind('staff')->create();
    UserRole::factory()->code('OPS')->create(['user_id' => $staff->id]);
    UserRole::factory()->code('FIN')->create(['user_id' => $staff->id]);
    UserRole::factory()->code('CE')->create(['user_id' => $staff->id, 'revoked_at' => now()]);

    $chosen = uiPropsOf($this->actingAs($staff)->withSession([SharedUiProps::ACTIVE_ROLE_SESSION_KEY => 'FIN'])->get('/_ui-test/page'))['auth']['user'];
    $stale = uiPropsOf($this->actingAs($staff)->withSession([SharedUiProps::ACTIVE_ROLE_SESSION_KEY => 'CE'])->get('/_ui-test/page'))['auth']['user'];

    expect($chosen['roles'])->toBe(['FIN', 'OPS'])
        ->and($chosen['active_role'])->toBe('FIN')
        // SetActiveRole (web group) replaces a role the user no longer holds by the fixed order (decision 34).
        ->and($stale['active_role'])->toBe('FIN')
        ->and($chosen['name'])->toBe('');
});

it('shares the permissions the bound lookup answers (fail closed by default)', function (): void {
    $user = User::factory()->create();
    app()->instance(PermissionLookup::class, new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return ['accounts.devices.manage_own'];
        }
    });

    expect(uiPropsOf($this->actingAs($user)->get('/_ui-test/page'))['auth']['permissions'])->toBe(['accounts.devices.manage_own']);
});

it('shares a null user for a guest', function (): void {
    expect(uiPropsOf($this->get('/_ui-test/page'))['auth'])->toBe(['user' => null, 'permissions' => []]);
});

it('uses the brand defaults while no setting definition exists (before WP-05)', function (): void {
    $brand = uiPropsOf($this->get('/_ui-test/page'))['brand'];

    expect($brand['name_en'])->toBe('Dorodi')
        ->and($brand['name_bn'])->toBe('দরদী')
        ->and($brand['name'])->toBe('দরদী')
        ->and($brand['logo_url'])->toBe('/brand/dorodi-mark-full-colour.svg')
        ->and($brand['css_vars']['--dorodi-primary-600'])->toBe('#0E7C74')
        ->and($brand['version'])->toBeString();
});

it('names the brand in the language of the page', function (): void {
    expect(uiPropsOf($this->get('/_ui-test/page'))['brand']['name'])->toBe('দরদী')
        ->and(uiPropsOf($this->withUnencryptedCookie('locale', 'en')->get('/_ui-test/page'))['brand']['name'])->toBe('Dorodi');
});

it('shows the English name on Bangla pages when the admin cleared the Bangla name', function (): void {
    uiPropsDefine('brand.name_bn', 'text', '');

    expect(uiPropsOf($this->get('/_ui-test/page'))['brand']['name'])->toBe('Dorodi');
});

it('falls back per key on a wrong type or a file id it cannot turn into a link (R13)', function (): void {
    uiPropsDefine('brand.name_en', 'text', 42);
    uiPropsDefine('brand.logo_file', 'file', '0193b6f2-7c1a-7000-8000-000000000001');

    $brand = uiPropsOf($this->withUnencryptedCookie('locale', 'en')->get('/_ui-test/page'))['brand'];

    expect($brand['name_en'])->toBe('Dorodi')
        ->and($brand['logo_url'])->toBe('/brand/dorodi-mark-full-colour.svg');
});

it('treats a null logo as the bundled mark', function (): void {
    uiPropsDefine('brand.logo_file', 'file', null);

    expect(uiPropsOf($this->get('/_ui-test/page'))['brand']['logo_url'])->toBe('/brand/dorodi-mark-full-colour.svg');
});

it('carries an admin primary colour and its derived scale into brand.css_vars', function (): void {
    uiPropsDefine('brand.colour_tokens', 'json', ['primary' => '#6B3FA0']);

    $vars = uiPropsOf($this->get('/_ui-test/page'))['brand']['css_vars'];

    expect($vars['--dorodi-primary-600'])->toBe('#6B3FA0')
        ->and($vars['--dorodi-primary-50'])->not->toBe('#E7F5F3')
        ->and($vars['--dorodi-primary-700'])->not->toBe('#0A5F59');
});

it('falls back to the design value for an invalid colour and drops an unknown token name', function (): void {
    uiPropsDefine('brand.colour_tokens', 'json', ['primary' => 'purple', 'glow' => '#123456']);

    $vars = uiPropsOf($this->get('/_ui-test/page'))['brand']['css_vars'];

    expect($vars['--dorodi-primary-600'])->toBe('#0E7C74')
        ->and(json_encode($vars))->not->toContain('123456');
});

it('falls back as a pair when an admin pair fails contrast', function (): void {
    uiPropsDefine('brand.colour_tokens', 'json', ['text' => '#BBBBBB', 'surface' => '#FFFFFF', 'danger' => '#B00020']);

    $vars = uiPropsOf($this->get('/_ui-test/page'))['brand']['css_vars'];

    expect($vars['--text-primary'])->toBe('#0F1B2A')
        ->and($vars['--surface-card'])->toBe('#FFFFFF')
        ->and($vars['--dorodi-danger-600'])->toBe('#B00020');
});

it('gives a staff user with column defaults English on an admin page (user columns ignored until WP-08, R1)', function (): void {
    $staff = User::factory()->kind('staff')->create();
    expect($staff->fresh()->locale)->toBe('bn');

    expect(uiPropsOf($this->actingAs($staff)->get('/_ui-test/admin'))['prefs']['locale'])->toBe('en');
});

it('reads digits, low data and large text from the settings (R1)', function (): void {
    uiPropsDefine('lang.digits', 'enum', 'bangla');
    uiPropsDefine('low_data.default_on', 'bool', true);
    uiPropsDefine('ui.large_text_default', 'bool', true);
    uiPropsDefine('lang.number_grouping', 'enum', 'international');

    $prefs = uiPropsOf($this->get('/_ui-test/page'))['prefs'];

    expect($prefs['digits'])->toBe('bangla')
        ->and($prefs['low_data'])->toBeTrue()
        ->and($prefs['large_text'])->toBeTrue()
        ->and($prefs['number_grouping'])->toBe('international');
});

it('defaults to latin digits, lakh grouping, light theme, no large text and no low data', function (): void {
    $prefs = uiPropsOf($this->get('/_ui-test/page'))['prefs'];

    expect($prefs)->toMatchArray([
        'locale' => 'bn', 'locales' => ['bn', 'en'], 'digits' => 'latin', 'number_grouping' => 'lakh',
        'large_text' => false, 'low_data' => false, 'theme' => 'light',
    ]);
});

it('lets the large text, low data and theme cookies win over the defaults, allow-listed (R23)', function (): void {
    $prefs = uiPropsOf($this->withUnencryptedCookies([
        'dorodi_large_text' => '1', 'dorodi_low_data' => '1', 'appearance' => 'dark',
    ])->get('/_ui-test/page'))['prefs'];

    expect($prefs['large_text'])->toBeTrue()->and($prefs['low_data'])->toBeTrue()->and($prefs['theme'])->toBe('dark');

    $odd = uiPropsOf($this->withUnencryptedCookies([
        'dorodi_large_text' => 'yes', 'appearance' => "dark';alert(1)//",
    ])->get('/_ui-test/page'))['prefs'];

    expect($odd['large_text'])->toBeFalse()->and($odd['theme'])->toBe('light');
});

it('shares the sidebar state from the dorodi_sidebar cookie, allow-listed', function (): void {
    expect(uiPropsOf($this->get('/_ui-test/page'))['sidebar'])->toBe('expanded')
        ->and(uiPropsOf($this->withUnencryptedCookie('dorodi_sidebar', 'rail')->get('/_ui-test/page'))['sidebar'])->toBe('rail')
        ->and(uiPropsOf($this->withUnencryptedCookie('dorodi_sidebar', '<b>')->get('/_ui-test/page'))['sidebar'])->toBe('expanded');
});

it('shares sample mode: on by default, off when the setting says so', function (): void {
    expect(uiPropsOf($this->get('/_ui-test/page'))['sampleMode'])->toBeTrue();

    uiPropsDefine('system.sample_mode', 'bool', false);

    expect(uiPropsOf($this->get('/_ui-test/page'))['sampleMode'])->toBeFalse();
});

it('keeps flash on the page object, not in the shared props (Inertia 3, R2)', function (): void {
    Route::middleware('web')->get('/_ui-test/flash', function () {
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved']);

        return Inertia::render('website/error');
    });

    $page = $this->get('/_ui-test/flash')->viewData('page');

    expect($page['props'])->not->toHaveKey('flash')
        ->and($page['flash'])->toBe(['toast' => ['type' => 'success', 'message' => 'Saved']]);
});

it('shares the step-up prompt and the auth problem to a signed-in user on the admin surface (lead change L-1)', function (): void {
    SettingsFixtures::bootRoutes();
    $minutes = app(SettingsService::class)->int('sessions.step_up_minutes');
    SettingsFixtures::adminLogin(['OPS']);

    $props = uiPropsOf($this->withSession([AuthProblem::FLASH => ['code' => 'pin_invalid', 'triesLeft' => 2]])->get('/_ui-test/admin')->assertOk());

    expect($props['stepUp'])->toBe(['url' => '/step-up', 'method' => 'pin', 'minutes' => $minutes])
        ->and($props['problem'])->toBe(['code' => 'pin_invalid', 'minutes' => null, 'triesLeft' => 2])
        ->and(uiPropsOf($this->get('/_ui-test/admin'))['problem'])->toBeNull();
});

it('asks for the authenticator code in the shared step-up prompt when the user signs in with one (L-1)', function (): void {
    SettingsFixtures::bootRoutes();
    $staff = SettingsFixtures::adminLogin(['ADM']);
    UserTwoFactor::factory()->totp()->create(['user_id' => $staff->id]);

    expect(uiPropsOf($this->get('/_ui-test/admin')->assertOk())['stepUp']['method'])->toBe('totp');
});

it('shares no step-up prompt and no problem to a guest or off the admin surface (L-1)', function (): void {
    SettingsFixtures::bootRoutes();
    $flash = [AuthProblem::FLASH => ['code' => 'pin_invalid', 'triesLeft' => 2]];

    $guest = uiPropsOf($this->withSession($flash)->get('/_ui-test/admin')->assertOk());

    $doctor = User::factory()->kind('doctor')->create();
    $console = uiPropsOf($this->actingAs($doctor)->withSession([...$flash, ...FlowsFixtures::webSession($doctor, Surface::Console)])->get('/_ui-test/page')->assertOk());

    expect($guest['stepUp'])->toBeNull()->and($guest['problem'])->toBeNull()
        ->and($console['stepUp'])->toBeNull()->and($console['problem'])->toBeNull();
});
