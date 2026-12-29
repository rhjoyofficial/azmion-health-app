<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Crypto\BlindIndex;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-15 decision 34, `support.alarm_phones`: nobody to five phones, each with a name and with the proof that a code was typed on
 * it. Only our own key makes that proof, so a number typed into the general settings page is refused there: a wrong one would be a
 * stranger who is woken, and one of ours who is not.
 */
final class AlarmPhones implements CrossSettingCheck
{
    public const string KEY = 'support.alarm_phones';

    public const int MOST = 5;

    public function keys(): array
    {
        return [self::KEY];
    }

    public static function proofOf(string $phone): string
    {
        return bin2hex(BlindIndex::of(BlindIndex::ALARM_PHONE, $phone));
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return 'must be a list of phones';
        }
        if (count($value) > self::MOST) {
            return 'holds at most '.self::MOST.' phones';
        }
        foreach ($value as $one) {
            if (! is_array($one) || array_diff(array_keys($one), ['name', 'phone', 'proof']) !== []
                || ! is_string($one['name'] ?? null) || trim($one['name']) === '' || mb_strlen($one['name']) > 60
                || ! is_string($one['phone'] ?? null) || $one['phone'] === '') {
                return 'each phone has a name of at most 60 characters, a phone and its proof';
            }
            if (! is_string($one['proof'] ?? null) || ! hash_equals(self::proofOf($one['phone']), $one['proof'])) {
                return 'a phone is added on the page Alarm phones, where a code proves it';
            }
        }

        return count(array_unique(array_column($value, 'phone'))) === count($value) ? null : 'holds one phone twice';
    }
}
