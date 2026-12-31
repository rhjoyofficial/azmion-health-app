<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 section 4 check 8, BR-10: `helper.triage` cannot be false while any other `helper.*` is true, at any scope
 * or scheduled time (R11). CrossSettingChecksTest pins HELPERS to every helper.* key of the catalogue.
 */
final class TriageOnWhileHelpersOn implements CrossSettingCheck
{
    public const string TRIAGE = 'helper.triage';

    public const array HELPERS = [
        'helper.general_info',
        'helper.doctor_finder',
        'helper.own_condition_to_duty_doctor',
        'helper.report_reader',
        'helper.rewording',
        'helper.medicine_explainer',
    ];

    public function keys(): array
    {
        return [self::TRIAGE, ...self::HELPERS];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if ($key === self::TRIAGE) {
            if ($value !== false) {
                return null;
            }
            foreach (self::HELPERS as $helper) {
                foreach ($settings->valuesFrom($helper, $effectiveFrom) as $found) {
                    if ($found['value'] === true) {
                        return "cannot be off while {$helper} is on".SettingPair::where($helper, $found, $effectiveFrom);
                    }
                }
            }

            return null;
        }

        if ($value !== true) {
            return null;
        }
        foreach ($settings->valuesFrom(self::TRIAGE, $effectiveFrom) as $found) {
            if ($found['value'] === false) {
                return 'cannot be on while '.self::TRIAGE.' is off'.SettingPair::where(self::TRIAGE, $found, $effectiveFrom);
            }
        }

        return null;
    }
}
