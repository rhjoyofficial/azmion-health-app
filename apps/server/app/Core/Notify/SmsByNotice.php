<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingsService;

/** Does this notice also go as SMS (`notifications.sms_by_notice`, plan-WP-15 decision 10)? Yes or no, nothing else is decided there. */
final class SmsByNotice
{
    public const string KEY = 'notifications.sms_by_notice';

    /** The reason of a row that must arrive and is not sent because the office has switched the SMS off: somebody calls instead. */
    public const string OFF = 'sms_off';

    public function __construct(private readonly SettingsService $settings) {}

    public function isOn(NoticeRule $rule): bool
    {
        if ($rule->switch === null) {
            return true;
        }
        $saved = $this->settings->json('notifications.sms_by_notice');
        // A name that is missing in a saved value counts as its default, so a later package can add one.
        $value = $saved[$rule->switch] ?? $this->default($rule->switch);

        return $rule->mark === null ? $value === true : is_array($value) && in_array($rule->mark, $value, true);
    }

    private function default(string $name): mixed
    {
        $default = SettingDefinition::query()->find(self::KEY)?->default_value;

        return is_array($default) ? $default[$name] ?? null : null;
    }
}
