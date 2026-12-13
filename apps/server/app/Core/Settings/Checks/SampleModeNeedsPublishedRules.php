<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetStatus;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 section 4 check 11, lead RT-14: `system.sample_mode` = false is refused while any active rule set is a
 * sample version (published by one person). The other half of the rule (no bookable `is_sample` doctor) joins
 * when the doctors table exists (WP-03 / doctors module).
 */
final class SampleModeNeedsPublishedRules implements CrossSettingCheck
{
    public function keys(): array
    {
        return ['system.sample_mode'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if ($value !== false) {
            return null;
        }

        $sampleKinds = RuleSet::query()
            ->where('status', RuleSetStatus::Active->value)
            ->where('sample_mode', true)
            ->orderBy('kind')
            ->toBase()
            ->pluck('kind')
            ->all();

        return $sampleKinds === []
            ? null
            : 'cannot be switched off while these active rule sets are sample versions: '.implode(', ', $sampleKinds);
    }
}
