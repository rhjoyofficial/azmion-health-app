<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetStatus;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * spec/08 section 4 check 11 and section 2.1, lead RT-14: `system.sample_mode` = false is refused while any active
 * rule set is a sample version (published by one person), or while any `is_sample` doctor is bookable (plan-WP-05
 * R9; WP-05 seeds 20 bookable sample doctors). Reads the doctors table directly: Core may not use a module's model.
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

        $reasons = [];
        $sampleKinds = RuleSet::query()
            ->where('status', RuleSetStatus::Active->value)
            ->where('sample_mode', true)
            ->orderBy('kind')
            ->toBase()
            ->pluck('kind')
            ->all();
        if ($sampleKinds !== []) {
            $reasons[] = 'these active rule sets are sample versions: '.implode(', ', $sampleKinds);
        }

        $bookableSampleDoctors = DB::table('doctors')->where('is_sample', true)->where('is_bookable', true)->count();
        if ($bookableSampleDoctors > 0) {
            $reasons[] = "{$bookableSampleDoctors} sample doctor(s) are bookable";
        }

        return $reasons === [] ? null : 'cannot be switched off while '.implode('; and ', $reasons);
    }
}
