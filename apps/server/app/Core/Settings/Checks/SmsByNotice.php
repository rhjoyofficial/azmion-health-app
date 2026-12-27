<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-15 decision 10: which notices also go out as SMS. Only the names of the default are known: what protects a person
 * (the account, money that leaves, a dangerous value) has no name here, so nobody can switch it off. A name that is missing
 * counts as its default, so a later package can add one.
 */
final class SmsByNotice implements CrossSettingCheck
{
    public const string KEY = 'notifications.sms_by_notice';

    /** The one value that is a list: the marks of `reminders.before_consult_minutes` that also go as SMS. */
    public const string REMINDERS = 'reminder_minutes';

    public function keys(): array
    {
        return [self::KEY];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null;
        }
        $known = SettingDefinition::query()->find(self::KEY)?->default_value;
        $unknown = array_diff(array_keys($value), is_array($known) ? array_keys($known) : []);
        if ($unknown !== []) {
            return 'does not know '.implode(', ', $unknown);
        }

        foreach ($value as $name => $on) {
            if ($name !== self::REMINDERS && ! is_bool($on)) {
                return "{$name} must be true or false";
            }
        }
        if (! array_key_exists(self::REMINDERS, $value)) {
            return null;
        }
        $marks = $value[self::REMINDERS];
        if (! is_array($marks) || ! array_is_list($marks)) {
            return self::REMINDERS.' must be a list';
        }
        $wrong = array_diff($marks, (array) $settings->fresh('reminders.before_consult_minutes'));

        return $wrong === [] ? null : implode(', ', array_map(strval(...), $wrong)).' is not in reminders.before_consult_minutes';
    }
}
