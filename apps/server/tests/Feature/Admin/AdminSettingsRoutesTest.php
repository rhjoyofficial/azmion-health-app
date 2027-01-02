<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Settings\Models\Setting;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Models\Speciality;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SettingsFixtures;

/*
 * The settings routes of plan-WP-09 (routes table, decisions 3 to 11 and 52): AD-32 list, the AD-33 editor with its
 * overrides and scheduled changes, preview, save, remove an override, cancel a scheduled change, history, and the
 * scope picker. The props are tested against resources/js/types/admin-pages.d.ts (the pages are group F's), with
 * Inertia visits, so no built page is needed. Who sees which key is SettingsVisibilityTest; the Core rules are the
 * Core settings tests. Here: the HTTP contract, the step-up, the stale save, the words.
 */

const ADMIN_SETTINGS_LIST_ROW = ['key', 'group', 'label', 'type', 'value', 'canSeeValue', 'canEdit', 'canSeeHistory',
    'sensitive', 'stepUpClass', 'overrideCount', 'nextScheduledAt', 'showUrl'];
const ADMIN_SETTINGS_SHOW = ['definition', 'canEdit', 'canSeeHistory', 'global', 'overrides', 'scheduled', 'write', 'actions'];
const ADMIN_SETTINGS_DEFINITION = ['key', 'label', 'description', 'type', 'min', 'max', 'allowed', 'scopes', 'effect',
    'sensitive', 'needsStepUp', 'stepUpClass', 'default'];
const ADMIN_SETTINGS_LEVEL = ['scope', 'scopeId', 'scopeLabel', 'value', 'isCleared', 'expectedVersion', 'clearUrl'];
const ADMIN_SETTINGS_SCHEDULED = ['changeId', 'scope', 'scopeId', 'scopeLabel', 'action', 'value', 'effectiveFrom', 'changedBy', 'cancelUrl'];
const ADMIN_SETTINGS_HISTORY_ROW = ['id', 'action', 'scope', 'scopeLabel', 'oldValue', 'newValue', 'reason', 'changedBy',
    'changedAt', 'effectiveFrom', 'cancelled', 'useAgainUrl'];
const ADMIN_SETTINGS_FEE = 'payments.platform_fee_bp';

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    $this->speciality = Speciality::factory()->create(['name_en' => 'Cardiology', 'name_bn' => 'হৃদরোগ']);
});

/** Values written before the visit, as the system actor (what the routes then show). */
function adminSettingsSeed(string $key, mixed $value, SettingScope $scope, ?string $at = null): string
{
    app(SettingsService::class)->asSystem()->set($key, $value, $scope, 'Seeded for the test', $at === null ? null : CarbonImmutable::parse($at));
    [$type, $id] = $scope->target();

    return (string) SettingChange::query()->where('key', $key)->where('scope_type', $type->value)->where('scope_id', $id)
        ->orderByDesc('version')->value('id');
}

/** @return array<string, mixed> the props of an Inertia visit, after checking the component */
function adminSettingsPage(mixed $test, string $url, string $component): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $response->assertOk();
    expect($response->json('component'))->toBe($component);

    return $response->json('props');
}

it('lists AD-32 with the row shape of the contract, labels in both languages, counts without values', function (): void {
    adminSettingsSeed(ADMIN_SETTINGS_FEE, 2500, SettingScope::speciality($this->speciality->id));
    adminSettingsSeed(ADMIN_SETTINGS_FEE, 2200, SettingScope::global(), '2027-02-01 03:00:00');
    SettingsFixtures::adminLogin(['ADM', 'ML']);

    $props = adminSettingsPage($this, '/admin/settings?filter[group]=payments', 'admin/settings/index');
    $rows = collect($props['settings']['data'])->keyBy('key');
    $fee = $rows[ADMIN_SETTINGS_FEE];

    expect(array_keys($props))->toContain('settings', 'groups', 'filters')
        ->and($props['filters'])->toBe(['group' => 'payments', 'q' => null, 'scope' => null])
        ->and(array_keys($fee))->toEqualCanonicalizing(ADMIN_SETTINGS_LIST_ROW)
        ->and($rows->keys()->every(fn (string $key): bool => str_starts_with($key, 'payments.')))->toBeTrue()
        ->and($fee['label']['en'])->toBeString()->not->toBe('')->not->toBe('settings_catalogue.payments.platform_fee_bp.label')
        ->and($fee['label']['bn'])->toBeString()->not->toBe('')->not->toBe($fee['label']['en'])
        ->and($fee['value'])->toBe(2000)
        ->and($fee['overrideCount'])->toBe(1)
        ->and($fee['nextScheduledAt'])->toBe('2027-02-01T09:00:00+06:00')
        ->and($fee['stepUpClass'])->toBe('money')
        ->and($fee['showUrl'])->toBe(url('/admin/settings/'.ADMIN_SETTINGS_FEE))
        ->and(collect($props['groups'])->pluck('key')->all())->toContain('payments', 'pin', 'coverage');
});

it('filters AD-32 by a word of the key or label, and by a scope the key may live at', function (): void {
    SettingsFixtures::adminLogin(['ADM', 'ML']);

    $byWord = collect(adminSettingsPage($this, '/admin/settings?filter[q]=max_attempts&limit=100', 'admin/settings/index')['settings']['data'])->pluck('key');
    $byScope = collect(adminSettingsPage($this, '/admin/settings?filter[scope]=doctor&limit=100', 'admin/settings/index')['settings']['data'])->pluck('key');
    $doctorKeys = array_column(array_filter(require database_path('data/settings-catalogue.php'), fn (array $row): bool => in_array('doctor', $row['scopes'], true)), 'key');

    expect($byWord->all())->toContain('pin.max_attempts', 'otp.max_attempts')
        ->and($byScope->all())->toEqualCanonicalizing($doctorKeys);
});

it('reads the list in a fixed number of queries, whatever the page size (no N+1)', function (): void {
    adminSettingsSeed(ADMIN_SETTINGS_FEE, 2500, SettingScope::speciality($this->speciality->id));
    SettingsFixtures::adminLogin(['ADM', 'ML']);
    $count = function (int $limit): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        adminSettingsPage($this, "/admin/settings?limit={$limit}", 'admin/settings/index');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // The first visit of a request cycle also loads the permission set into its cache: warm it, then compare.
    $count(5);

    expect($count(5))->toBe($count(100));
});

it('shows the editor: definition, global, overrides with their names, scheduled changes, the action URLs', function (): void {
    adminSettingsSeed(ADMIN_SETTINGS_FEE, 2500, SettingScope::speciality($this->speciality->id));
    $scheduled = adminSettingsSeed(ADMIN_SETTINGS_FEE, 2200, SettingScope::global(), '2027-02-01 03:00:00');
    SettingsFixtures::adminLogin(['ADM', 'ML']);
    $base = url('/admin/settings/'.ADMIN_SETTINGS_FEE);

    $props = adminSettingsPage($this, '/admin/settings/'.ADMIN_SETTINGS_FEE, 'admin/settings/show');

    // The shared props of every page (SharedPropsTest pins that set) are left out, as AuthPagesWiringTest does.
    expect(array_keys(array_diff_key($props, array_flip(['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson']))))->toEqualCanonicalizing(ADMIN_SETTINGS_SHOW)
        ->and(array_keys($props['definition']))->toEqualCanonicalizing(ADMIN_SETTINGS_DEFINITION)
        ->and($props['definition']['scopes'])->toBe(['global', 'speciality', 'doctor'])
        ->and($props['definition']['default'])->toBe(2000)
        ->and($props['definition']['needsStepUp'])->toBeTrue()
        ->and($props['canEdit'])->toBeTrue()
        ->and($props['write'])->toBe(['stepUp' => true])
        ->and(array_keys($props['global']))->toEqualCanonicalizing(ADMIN_SETTINGS_LEVEL)
        // The global level holds the scheduled 2200 as its latest write (version 1) and 2000 (the default) now.
        ->and($props['global'])->toMatchArray(['scope' => 'global', 'scopeId' => null, 'scopeLabel' => null, 'value' => 2000,
            'isCleared' => false, 'expectedVersion' => 1, 'clearUrl' => null])
        ->and($props['overrides'])->toHaveCount(1)
        ->and($props['overrides'][0])->toMatchArray(['scope' => 'speciality', 'scopeId' => $this->speciality->id,
            'scopeLabel' => 'Cardiology', 'value' => 2500, 'isCleared' => false, 'expectedVersion' => 1,
            'clearUrl' => "{$base}/overrides/speciality/{$this->speciality->id}"])
        ->and($props['scheduled'])->toHaveCount(1)
        ->and(array_keys($props['scheduled'][0]))->toEqualCanonicalizing(ADMIN_SETTINGS_SCHEDULED)
        ->and($props['scheduled'][0])->toMatchArray(['changeId' => $scheduled, 'scope' => 'global', 'action' => 'set',
            'value' => 2200, 'effectiveFrom' => '2027-02-01T09:00:00+06:00', 'cancelUrl' => "{$base}/scheduled/{$scheduled}/cancel"])
        ->and($props['actions'])->toBe([
            'preview' => "{$base}/preview",
            'save' => $base,
            'history' => "{$base}/history",
            'scopeTargets' => ['speciality' => url('/admin/settings/scope-targets/speciality'), 'doctor' => url('/admin/settings/scope-targets/doctor')],
            'back' => url('/admin/settings'),
        ]);
});

it('starts the editor with an old value from the history ("Use this value again")', function (): void {
    $old = adminSettingsSeed(ADMIN_SETTINGS_FEE, 2400, SettingScope::global());
    $this->clock->advance('1 minute');
    adminSettingsSeed(ADMIN_SETTINGS_FEE, 2100, SettingScope::global());
    $other = adminSettingsSeed('quality.sample_bp', 700, SettingScope::global());
    SettingsFixtures::adminLogin(['ADM', 'ML']);

    $with = adminSettingsPage($this, '/admin/settings/'.ADMIN_SETTINGS_FEE.'?use='.$old, 'admin/settings/show');
    $otherKey = adminSettingsPage($this, '/admin/settings/'.ADMIN_SETTINGS_FEE.'?use='.$other, 'admin/settings/show');
    $without = adminSettingsPage($this, '/admin/settings/'.ADMIN_SETTINGS_FEE, 'admin/settings/show');

    expect($with['prefill'])->toBe(2400)
        ->and($otherKey)->not->toHaveKey('prefill')
        ->and($without)->not->toHaveKey('prefill');
});

it('answers 404 for a dotted key that does not exist, and leaves the own-account routes alone', function (): void {
    SettingsFixtures::adminLogin(['ADM', 'ML']);

    $this->get('/admin/settings/no.such_key')->assertNotFound();
    $this->get('/admin/settings/no.such_key/history')->assertNotFound();
    $routes = app('router')->getRoutes();
    expect($routes->match(Request::create('/admin/settings/security'))->getName())->toBe('admin.settings.security')
        ->and($routes->match(Request::create('/admin/settings/scope-targets/area'))->getName())->toBe('admin.settings.scope-targets')
        ->and($routes->match(Request::create('/admin/settings/pin.max_attempts'))->getName())->toBe('admin.settings.show');
});

it('previews a value: checked, effect, problems and warnings, and saves nothing', function (): void {
    SettingsFixtures::adminLogin(['ADM', 'ML']);

    $ok = $this->postJson('/admin/settings/pin.max_attempts/preview', ['value' => 3, 'scope' => 'global', 'scopeId' => null,
        'effectiveFrom' => null, 'expectedVersion' => 0]);
    $ok->assertOk();
    $later = $this->postJson('/admin/settings/uploads.target_kb/preview', ['value' => 2048, 'scope' => 'global',
        'effectiveFrom' => '2027-02-01 09:00', 'expectedVersion' => 0])->assertOk();
    $bad = $this->postJson('/admin/settings/pin.max_attempts/preview', ['value' => 'three', 'scope' => 'global', 'expectedVersion' => 0])->assertOk();

    expect($ok->json())->toBe([
        'value' => 3, 'effect' => 'now', 'effectiveFrom' => '2027-01-15T12:00:00+06:00', 'problems' => [],
        'warnings' => [(string) __('admin_settings.warning.sign_in_stricter')],
    ])
        ->and($later->json('effect'))->toBe('new_records')
        ->and($later->json('effectiveFrom'))->toBe('2027-02-01T09:00:00+06:00')
        ->and($bad->json('problems'))->toBe(['Type a whole number.'])
        ->and(SettingChange::query()->count())->toBe(0);
});

it('refuses a preview of a scope the key cannot live at, a missing target, a past time, a stale version', function (): void {
    adminSettingsSeed('pin.max_attempts', 6, SettingScope::global());
    SettingsFixtures::adminLogin(['ADM', 'ML']);
    $url = '/admin/settings/'.ADMIN_SETTINGS_FEE.'/preview';

    $this->postJson('/admin/settings/pin.max_attempts/preview', ['value' => 4, 'scope' => 'doctor', 'scopeId' => (string) Str::uuid(), 'expectedVersion' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('scope');
    $this->postJson($url, ['value' => 2500, 'scope' => 'speciality', 'expectedVersion' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('scopeId');
    $this->postJson($url, ['value' => 2500, 'scope' => 'global', 'effectiveFrom' => '2027-01-15 11:00', 'expectedVersion' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('effectiveFrom');
    $this->postJson('/admin/settings/pin.max_attempts/preview', ['value' => 4, 'scope' => 'global', 'expectedVersion' => 0])
        ->assertStatus(409)->assertJsonPath('code', StaleWrite::CODE);
});

it('saves a value with a fresh step-up and goes back to the editor with a toast', function (): void {
    SettingsFixtures::adminLogin(['ADM', 'ML'], stepUp: true);

    $response = $this->withHeaders(SettingsFixtures::inertia())->put('/admin/settings/'.ADMIN_SETTINGS_FEE, [
        'value' => 2500, 'scope' => 'speciality', 'scopeId' => $this->speciality->id, 'effectiveFrom' => null,
        'expectedVersion' => 0, 'reason' => 'Dearer speciality', 'confirmWarnings' => true,
    ]);

    $response->assertStatus(303)->assertRedirect(url('/admin/settings/'.ADMIN_SETTINGS_FEE))
        ->assertSessionHas('inertia.flash_data.toast');
    expect(app(SettingsService::class)->int(ADMIN_SETTINGS_FEE, SettingScope::lookup(speciality: $this->speciality->id)))->toBe(2500)
        ->and(SettingChange::query()->sole()->reason)->toBe('Dearer speciality');
});

it('schedules a value from a Dhaka wall-clock time', function (): void {
    SettingsFixtures::adminLogin(['ADM', 'ML'], stepUp: true);

    $this->withHeaders(SettingsFixtures::inertia())->put('/admin/settings/uploads.target_kb', [
        'value' => 2048, 'scope' => 'global', 'effectiveFrom' => '2027-02-01 09:00', 'expectedVersion' => 0, 'reason' => 'Bigger scans',
    ])->assertStatus(303);

    expect(SettingChange::query()->sole()->effective_from->toIso8601ZuluString())->toBe('2027-02-01T03:00:00Z');
});

it('asks for a step-up first on a key that needs one, and saves nothing', function (): void {
    SettingsFixtures::adminLogin(['ADM', 'ML']);
    $body = ['value' => 4, 'scope' => 'global', 'expectedVersion' => 0, 'reason' => 'Tighter'];

    $this->withHeaders(SettingsFixtures::inertia(url('/admin/settings/pin.max_attempts')))->put('/admin/settings/pin.max_attempts', $body)
        ->assertStatus(303)
        ->assertSessionHas('auth_problem', fn (array $problem): bool => $problem['code'] === 'step_up_required');
    // withHeaders() above stays on every later request of the test: drop the Inertia headers for the JSON call.
    $this->flushHeaders()->putJson('/admin/settings/pin.max_attempts', $body)->assertForbidden()->assertJsonPath('code', 'step_up_required');

    expect(SettingChange::query()->count())->toBe(0);
});

it('saves a key that needs no step-up without one', function (): void {
    SettingsFixtures::adminLogin(['ADM', 'ML']);

    $this->withHeaders(SettingsFixtures::inertia())->put('/admin/settings/quality.sample_bp', [
        'value' => 800, 'scope' => 'global', 'expectedVersion' => 0, 'reason' => 'More samples',
    ])->assertStatus(303);

    expect(app(SettingsService::class)->int('quality.sample_bp'))->toBe(800);
});

it('answers a save from an older page with the stale_write and its redirect to the form', function (): void {
    adminSettingsSeed('quality.sample_bp', 600, SettingScope::global());
    SettingsFixtures::adminLogin(['ADM', 'ML']);
    $page = url('/admin/settings/quality.sample_bp');

    $response = $this->withHeaders(SettingsFixtures::inertia($page))->put('/admin/settings/quality.sample_bp', [
        'value' => 800, 'scope' => 'global', 'expectedVersion' => 0, 'reason' => 'Old page',
    ]);

    $response->assertStatus(409)->assertHeader('X-Inertia-Redirect', $page)->assertJsonPath('code', StaleWrite::CODE);
    expect(app(SettingsService::class)->int('quality.sample_bp'))->toBe(600);
});

it('sends a refused value back to the form with the reason, and asks for a reason', function (): void {
    SettingsFixtures::adminLogin(['ADM', 'ML']);
    $page = url('/admin/settings/quality.sample_bp');

    $this->withHeaders(SettingsFixtures::inertia($page))->put('/admin/settings/quality.sample_bp', [
        'value' => 20000, 'scope' => 'global', 'expectedVersion' => 0, 'reason' => 'Too many',
    ])->assertRedirect($page)->assertSessionHasErrors('value');
    $this->withHeaders(SettingsFixtures::inertia($page))->put('/admin/settings/quality.sample_bp', [
        'value' => 800, 'scope' => 'global', 'expectedVersion' => 0, 'reason' => '',
    ])->assertRedirect($page)->assertSessionHasErrors('reason');

    expect(SettingChange::query()->count())->toBe(0);
});

it('says what is wrong with a value in plain words, never with a key', function (string $key, mixed $value, string $words): void {
    SettingsFixtures::adminLogin(['ADM', 'ML'], stepUp: true);
    $page = url("/admin/settings/{$key}");
    $sent = ['value' => $value, 'scope' => 'global', 'expectedVersion' => 0];

    expect($this->postJson("/admin/settings/{$key}/preview", $sent)->assertOk()->json('problems'))->toBe([$words]);
    $this->withHeaders(SettingsFixtures::inertia($page))->put("/admin/settings/{$key}", [...$sent, 'reason' => 'Try'])
        ->assertRedirect($page)->assertSessionHasErrors(['value' => $words]);
})->with([
    'too small' => ['booking.hold_minutes', 1, 'Must be at least 3.'],
    'too large' => ['booking.max_days_ahead', 91, 'Must be at most 90.'],
    'more than all of it' => ['quality.sample_bp', 20000, 'Must be at most 100%.'],
    'a rule between two settings' => ['slots.generate_ahead_days', 7, 'Slot generation horizon would leave free times made 7 days ahead while patients may book 30 days ahead'],
]);

it('removes an override (a clear change) and refuses the global level', function (): void {
    adminSettingsSeed(ADMIN_SETTINGS_FEE, 2500, SettingScope::speciality($this->speciality->id));
    SettingsFixtures::adminLogin(['ADM', 'ML'], stepUp: true);
    $base = '/admin/settings/'.ADMIN_SETTINGS_FEE;

    $this->withHeaders(SettingsFixtures::inertia())->delete("{$base}/overrides/speciality/{$this->speciality->id}", [
        'expectedVersion' => 1, 'reason' => 'Back to the global fee',
    ])->assertStatus(303)->assertRedirect(url($base));
    $this->withHeaders(SettingsFixtures::inertia())->delete("{$base}/overrides/global/{$this->speciality->id}", [
        'expectedVersion' => 1, 'reason' => 'r',
    ])->assertNotFound();

    expect(SettingChange::query()->where('action', 'clear')->count())->toBe(1)
        ->and(Setting::query()->where('scope_type', 'speciality')->sole()->getAttribute('is_cleared'))->toBeTrue();
});

it('sends the refusal of a clear with nothing to remove back to the form', function (): void {
    SettingsFixtures::adminLogin(['ADM', 'ML'], stepUp: true);
    $page = url('/admin/settings/'.ADMIN_SETTINGS_FEE);

    $this->withHeaders(SettingsFixtures::inertia($page))->delete('/admin/settings/'.ADMIN_SETTINGS_FEE."/overrides/speciality/{$this->speciality->id}", [
        'expectedVersion' => 0, 'reason' => 'Nothing there',
    ])->assertRedirect($page)->assertSessionHasErrors('setting');
});

it('cancels a scheduled change, and answers 404 for a change of another key', function (): void {
    $scheduled = adminSettingsSeed('quality.sample_bp', 900, SettingScope::global(), '2027-02-01 03:00:00');
    $elsewhere = adminSettingsSeed('uploads.target_kb', 2048, SettingScope::global(), '2027-02-01 03:00:00');
    SettingsFixtures::adminLogin(['ADM', 'ML']);

    $this->withHeaders(SettingsFixtures::inertia())->post("/admin/settings/quality.sample_bp/scheduled/{$elsewhere}/cancel", [
        'expectedVersion' => 1, 'reason' => 'r',
    ])->assertNotFound();
    $this->withHeaders(SettingsFixtures::inertia())->post("/admin/settings/quality.sample_bp/scheduled/{$scheduled}/cancel", [
        'expectedVersion' => 1, 'reason' => 'Not in February',
    ])->assertStatus(303)->assertRedirect(url('/admin/settings/quality.sample_bp'));

    expect(SettingChange::query()->where('action', 'cancel')->sole()->getAttribute('cancels_change_id'))->toBe($scheduled);
});

it('shows the history newest first, with cancels marked and "Use this value again" for an editor', function (): void {
    $first = adminSettingsSeed('quality.sample_bp', 600, SettingScope::global());
    $this->clock->advance('1 hour');
    $scheduled = adminSettingsSeed('quality.sample_bp', 900, SettingScope::global(), '2027-02-01 03:00:00');
    $this->clock->advance('1 hour');
    app(SettingsService::class)->asSystem()->cancel($scheduled, 'Not in February');
    SettingsFixtures::adminLogin(['ADM', 'ML']);

    $props = adminSettingsPage($this, '/admin/settings/quality.sample_bp/history', 'admin/settings/history');
    $rows = $props['history']['data'];

    expect($props['definition'])->toMatchArray(['key' => 'quality.sample_bp', 'type' => 'bp'])
        ->and(array_keys($props['definition']))->toEqualCanonicalizing(['key', 'label', 'type'])
        ->and($props['actions'])->toBe(['back' => url('/admin/settings/quality.sample_bp')])
        ->and(array_map(fn (array $row): string => $row['action'], $rows))->toBe(['cancel', 'set', 'set'])
        ->and(array_keys($rows[0]))->toEqualCanonicalizing(ADMIN_SETTINGS_HISTORY_ROW)
        ->and($rows[1]['id'])->toBe($scheduled)
        ->and($rows[1]['cancelled'])->toMatchArray(['at' => DhakaTime::toDhaka(CarbonImmutable::parse('2027-01-15 08:00:00'))->toIso8601String()])
        ->and($rows[1]['cancelled']['by'])->toBeString()->not->toBe('')
        ->and($rows[2]['id'])->toBe($first)
        ->and($rows[2]['cancelled'])->toBeNull()
        ->and($rows[2])->toMatchArray(['scope' => 'global', 'scopeLabel' => null, 'oldValue' => null, 'newValue' => 600,
            'reason' => 'Seeded for the test', 'changedAt' => '2027-01-15T12:00:00+06:00', 'effectiveFrom' => '2027-01-15T12:00:00+06:00',
            'useAgainUrl' => url('/admin/settings/quality.sample_bp?use='.$first)])
        ->and($rows[0]['useAgainUrl'])->toBeNull();
});

it('gives the approver the history without a way to use a value again', function (): void {
    adminSettingsSeed('quality.sample_bp', 600, SettingScope::global());
    SettingsFixtures::adminLogin(['APR']);

    $props = adminSettingsPage($this, '/admin/settings/quality.sample_bp/history', 'admin/settings/history');

    expect($props['history']['data'][0]['useAgainUrl'])->toBeNull();
});

it('leads the approver from the history back to the list, as the setting itself is closed to them', function (): void {
    SettingsFixtures::adminLogin(['APR']);

    $props = adminSettingsPage($this, '/admin/settings/quality.sample_bp/history', 'admin/settings/history');

    expect($props['actions'])->toBe(['back' => url('/admin/settings')]);
    adminSettingsPage($this, '/admin/settings', 'admin/settings/index');
});

it('links from the list only to what opens for that role', function (string $role): void {
    SettingsFixtures::adminLogin([$role]);
    $rows = [];
    foreach (['brand', 'booking', 'payments', 'ai', 'quality'] as $group) {
        foreach (adminSettingsPage($this, "/admin/settings?filter[group]={$group}", 'admin/settings/index')['settings']['data'] as $row) {
            // One of each kind: where a row leads hangs on its class and on whether the value is shown.
            $rows[$row['stepUpClass'].($row['canSeeValue'] ? ' with' : ' without').' value'] ??= $row['showUrl'];
        }
    }

    expect($rows)->not->toBe([]);
    foreach ($rows as $kind => $url) {
        expect($this->withHeaders(SettingsFixtures::inertia())->get($url)->getStatusCode())->toBe(200, "{$role}, {$kind}: {$url}");
    }
})->with(['APR', 'ADM', 'FIN', 'ML']);

it('refuses every write of a reader who may see the value but not edit it (FIN on a money key)', function (): void {
    $scheduled = adminSettingsSeed(ADMIN_SETTINGS_FEE, 2200, SettingScope::global(), '2027-02-01 03:00:00');
    SettingsFixtures::adminLogin(['FIN'], stepUp: true);
    $base = '/admin/settings/'.ADMIN_SETTINGS_FEE;

    $props = adminSettingsPage($this, $base, 'admin/settings/show');
    $this->postJson("{$base}/preview", ['value' => 2500, 'scope' => 'global', 'expectedVersion' => 1])->assertForbidden();
    $this->putJson($base, ['value' => 2500, 'scope' => 'global', 'expectedVersion' => 1, 'reason' => 'r'])->assertForbidden();
    $this->postJson("{$base}/scheduled/{$scheduled}/cancel", ['expectedVersion' => 1, 'reason' => 'r'])->assertForbidden();

    expect($props['canEdit'])->toBeFalse()
        ->and($props['actions']['preview'])->toBeNull()
        ->and($props['actions']['save'])->toBeNull()
        ->and($props['actions']['history'])->toBeNull()
        ->and($props['scheduled'][0]['cancelUrl'])->toBeNull()
        ->and(SettingChange::query()->count())->toBe(1);
});
