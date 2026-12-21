<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\BrandTokens;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The brand version history on AD-38 (plan-WP-09 decision 56, spec/06 AD-38, FL-61 step 1): the `setting_changes`
 * rows of the five brand keys, newest first, page mode: who, when (Dhaka), which key, old and new value (a logo as
 * its picture link), the reason and the brand_version the row made. Only brand keys; ADM only.
 */

const BRAND_HISTORY_ROW = ['id', 'key', 'oldValue', 'newValue', 'oldLogoUrl', 'newLogoUrl', 'reason', 'changedBy', 'changedAt', 'brandVersion'];

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** @param array<string, mixed> $change */
function brandHistorySave(mixed $test, int $version, array $change, string $reason): void
{
    $test->putJson('/admin/brand', $change + [
        'nameEn' => 'Dorodi', 'nameBn' => 'দরদী', 'colourTokens' => BrandTokens::DESIGN, 'supportPhone' => 'Sample 09600-000000',
        'logoFileId' => null, 'brandVersion' => $version, 'reason' => $reason,
    ])->assertStatus(303);
}

it('lists the brand changes newest first with the version each made, logos as links, and no other key', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    app(SettingsService::class)->asSystem()->set('payments.platform_fee_bp', 2100, SettingScope::global(), 'Not a brand key');
    $logo = app(FileStore::class)->storeGenerated(ObjectPath::brand(), ContentFixtures::png(), 'image/png');

    brandHistorySave($this, 0, ['nameEn' => 'Dorodi Care', 'supportPhone' => '09611-123456'], 'First refresh');
    $this->clock->advance('PT1M');
    brandHistorySave($this, 2, ['nameEn' => 'Dorodi Care', 'supportPhone' => '09611-123456', 'logoFileId' => $logo->id], 'New logo');

    $response = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/brand/history');
    $response->assertOk();
    $props = $response->json('props');
    $rows = $props['history']['data'];

    expect($response->json('component'))->toBe('admin/brand/history')
        ->and($rows)->toHaveCount(3)
        ->and(array_keys($rows[0]))->toEqualCanonicalizing(BRAND_HISTORY_ROW)
        ->and(collect($rows)->pluck('key')->all())->toBe(['brand.logo_file', 'brand.support_phone', 'brand.name_en'])
        ->and(collect($rows)->pluck('brandVersion')->all())->toBe([3, 2, 1])
        ->and($rows[0])->toMatchArray(['oldValue' => null, 'newValue' => $logo->id, 'oldLogoUrl' => null, 'reason' => 'New logo'])
        ->and($rows[0]['newLogoUrl'])->toEndWith("/brand/logo/{$logo->id}")
        ->and($rows[2])->toMatchArray(['oldValue' => null, 'newValue' => 'Dorodi Care', 'newLogoUrl' => null, 'reason' => 'First refresh'])
        ->and($rows[0]['changedBy'])->toBeString()->not->toBe('')
        ->and($rows[0]['changedAt'])->toEndWith('+06:00')
        ->and($props['history']['meta'])->toHaveKey('total')
        ->and($props['actions']['back'])->toEndWith('/admin/brand')
        ->and($props['actions']['useAgain'])->toEndWith('/admin/brand');
});

it('shows an empty history before the first brand save', function (): void {
    SettingsFixtures::adminLogin(['ADM']);

    expect($this->withHeaders(SettingsFixtures::inertia())->get('/admin/brand/history')->assertOk()->json('props.history.data'))->toBe([]);
});

it('opens the brand history to ADM only', function (string $role): void {
    SettingsFixtures::adminLogin([$role]);

    $this->get('/admin/brand/history')->assertForbidden();
})->with(['OPS', 'CE', 'FIN']);
