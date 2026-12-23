<?php

declare(strict_types=1);

use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\SettingsService;
use Tests\Support\SettingsFixtures;

/*
 * The switch that opens the public website to search engines (site.indexing_enabled, shared base of WP-10 and WP-11)
 * can be used from the normal settings pages, AD-32 and AD-33: by an admin with a fresh step-up, by nobody else.
 */

const INDEXING_SETTING_URL = '/admin/settings/site.indexing_enabled';

beforeEach(function (): void {
    SettingsFixtures::bootRoutes();
});

/** @return array<string, mixed> the body of a save */
function indexingSettingBody(bool $value, int $version): array
{
    return ['value' => $value, 'scope' => 'global', 'scopeId' => null, 'effectiveFrom' => null, 'expectedVersion' => $version,
        'reason' => $value ? 'The website is ready for search engines' : 'Closed again'];
}

it('lets an admin with a fresh step-up switch indexing on and off again through the settings routes', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    $settings = app(SettingsService::class);

    $this->postJson(INDEXING_SETTING_URL.'/preview', indexingSettingBody(true, 0))->assertOk()->assertJsonPath('problems', []);
    expect($settings->bool('site.indexing_enabled'))->toBeFalse();

    $this->withHeaders(SettingsFixtures::inertia());
    $this->put(INDEXING_SETTING_URL, indexingSettingBody(true, 0))->assertStatus(303)->assertRedirect(url(INDEXING_SETTING_URL));
    expect($settings->bool('site.indexing_enabled'))->toBeTrue();

    $this->put(INDEXING_SETTING_URL, indexingSettingBody(false, 1))->assertStatus(303)->assertRedirect(url(INDEXING_SETTING_URL));
    expect($settings->bool('site.indexing_enabled'))->toBeFalse()
        ->and(SettingChange::query()->where('key', 'site.indexing_enabled')->count())->toBe(2);
});

it('gives the admin a page that can save it, reached from the list', function (): void {
    SettingsFixtures::adminLogin(['ADM']);
    $this->withHeaders(SettingsFixtures::inertia());

    $row = collect($this->get('/admin/settings?filter[group]=site')->assertOk()->json('props.settings.data'))->firstWhere('key', 'site.indexing_enabled');
    $page = $this->get(INDEXING_SETTING_URL)->assertOk()->json('props');

    expect($row['showUrl'])->toBe(url(INDEXING_SETTING_URL))
        ->and($row['canEdit'])->toBeTrue()
        ->and($page['canEdit'])->toBeTrue()
        ->and($page['write'])->toBe(['stepUp' => true])
        ->and($page['actions']['save'])->toBe(url(INDEXING_SETTING_URL));
});

it('refuses the switch without a fresh step-up, asks for one, and saves nothing', function (): void {
    SettingsFixtures::adminLogin(['ADM']);

    $this->putJson(INDEXING_SETTING_URL, indexingSettingBody(true, 0))->assertForbidden()->assertJsonPath('code', 'step_up_required');

    expect(app(SettingsService::class)->bool('site.indexing_enabled'))->toBeFalse()
        ->and(SettingChange::query()->count())->toBe(0);
});

it('refuses a role without settings.edit, whatever step-up it holds', function (string $role, int $status): void {
    SettingsFixtures::adminLogin([$role], stepUp: true);

    $this->postJson(INDEXING_SETTING_URL.'/preview', indexingSettingBody(true, 0))->assertStatus($status);
    $refused = $this->putJson(INDEXING_SETTING_URL, indexingSettingBody(true, 0))->assertStatus($status);

    expect($refused->json('code'))->not->toBe('step_up_required')
        ->and(app(SettingsService::class)->bool('site.indexing_enabled'))->toBeFalse()
        ->and(SettingChange::query()->count())->toBe(0);
})->with([
    // A role that may not even see the key is told it does not exist (SettingDefinitionPolicy).
    'medical lead' => ['ML', 404],
    'finance' => ['FIN', 404],
    'content editor' => ['CE', 404],
    'approver, who reads its history' => ['APR', 403],
]);
