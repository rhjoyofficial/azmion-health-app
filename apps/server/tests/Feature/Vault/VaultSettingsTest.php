<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Vault\Support\UploadLimits;
use Tests\Support\FactorsFixtures;
use Tests\Support\VaultFixtures;

/* plan-WP-18 decision 48: the settings of the vault that come with 18a, and the two rules between settings. */

beforeEach(function (): void {
    VaultFixtures::boot();
    $this->actingAs(User::factory()->create());
    FactorsFixtures::allowSettings();
    $this->settings = app(SettingsService::class);
    $this->save = fn (string $key, mixed $value) => $this->settings->set($key, $value, SettingScope::global(), 'test');
});

it('starts with the numbers of the plan and refuses one outside its range', function (string $key, int $default, int $min, int $max): void {
    expect($this->settings->int($key))->toBe($default)
        ->and(fn () => ($this->save)($key, $min - 1))->toThrow(InvalidSettingValue::class)
        ->and(fn () => ($this->save)($key, $max + 1))->toThrow(InvalidSettingValue::class);
})->with([
    'pages of one paper' => ['vault.item_max_pages', 20, 1, 50],
    'the kept original PDF, in MB (CR-30)' => ['vault.pdf_original_max_mb', 10, 1, 50],
    'papers in one share' => ['vault.share_max_items', 20, 1, 50],
    'the longest share, in hours' => ['vault.share_custom_max_hours', 720, 1, 8760],
    'open uploads of one login in one vault' => ['vault.max_open_uploads', 10, 1, 100],
    'what one vault may hold, in MB' => ['vault.max_stored_mb', 2048, 100, 51200],
]);

it('never offers a share window longer than the longest one allowed', function (): void {
    expect(fn () => ($this->save)('vault.share_custom_max_hours', 719))
        ->toThrow(InvalidSettingValue::class, 'would offer a share window (720 hours) longer than the longest one allowed (719 hours)')
        ->and(fn () => ($this->save)('vault.share_window_presets', [24, 1000, 72]))
        ->toThrow(InvalidSettingValue::class, 'would offer a share window (1000 hours) longer than the longest one allowed (720 hours)');

    ($this->save)('vault.share_window_presets', [24, 72]);
    ($this->save)('vault.share_custom_max_hours', 72);

    expect($this->settings->int('vault.share_custom_max_hours'))->toBe(72);
});

it('never makes a page smaller than small print can be read', function (): void {
    expect(fn () => ($this->save)('uploads.target_kb', UploadLimits::MIN_TARGET_KB - 1))
        ->toThrow(InvalidSettingValue::class, 'would make small print unreadable (at least '.UploadLimits::MIN_TARGET_KB.' KB)');

    ($this->save)('uploads.target_kb', UploadLimits::MIN_TARGET_KB);

    expect($this->settings->int('uploads.target_kb'))->toBe(UploadLimits::MIN_TARGET_KB);
});
