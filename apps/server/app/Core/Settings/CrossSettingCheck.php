<?php

declare(strict_types=1);

namespace App\Core\Settings;

use Carbon\CarbonImmutable;

/**
 * A rule between settings (spec/08 section 4), run on save inside the write transaction; a failing save is refused.
 * Register with: $this->app->tag([MyCheck::class], SettingsService::CROSS_CHECKS);
 * Read other settings with $settings->fresh(), never get(): the check must see committed values, not the cache.
 */
interface CrossSettingCheck
{
    /** @return list<string> the keys whose save runs this check */
    public function keys(): array;

    /** Why the new value may not be saved, or null when it may. */
    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string;
}
