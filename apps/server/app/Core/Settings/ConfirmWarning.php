<?php

declare(strict_types=1);

namespace App\Core\Settings;

/**
 * A warning the AD-33 confirm dialog shows before a save (plan-WP-09 decision 8). It never blocks: the save goes
 * through whatever it says (a rule that must refuse is a CrossSettingCheck). Registered with the container tag
 * SettingsService::CONFIRM_WARNINGS; SettingsService::warnings() and preview() ask every one whose keys() hold the key.
 */
interface ConfirmWarning
{
    /** @return list<string> the setting keys this warning looks at */
    public function keys(): array;

    /**
     * The warnings for saving $value on $key at $scope (empty when there is nothing to say). $value has passed its
     * type check.
     *
     * @return list<WarningText>
     */
    public function warnings(string $key, mixed $value, SettingScope $scope, SettingsService $settings): array;
}
