<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Crypto\BlindIndex;
use App\Core\Phone\BdPhone;
use App\Core\Settings\AlarmPhoneNumbers;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-15 decision 34, `support.alarm_phones`: nobody to five phones, each with a name, its mask, and the proof that a code was
 * typed on it. The proof leads to the whole number, which AlarmPhoneNumbers keeps; the setting never holds it. So a number typed into the
 * general settings page is refused there: a wrong one would be a stranger who is woken, and one of ours who is not.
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
        $kept = AlarmPhoneNumbers::of(array_values(array_filter(array_map(fn (mixed $one): mixed => is_array($one) ? $one['proof'] ?? null : null, $value), is_string(...))));
        foreach ($value as $one) {
            if (! is_array($one) || array_diff(array_keys($one), ['name', 'phone', 'proof']) !== []
                || ! is_string($one['name'] ?? null) || trim($one['name']) === '' || mb_strlen($one['name']) > 60
                || ! is_string($one['phone'] ?? null) || $one['phone'] === '') {
                return 'each phone has a name of at most 60 characters, a phone and its proof';
            }
            $phone = is_string($one['proof'] ?? null) ? $kept[$one['proof']] ?? null : null;
            if ($phone === null || $one['phone'] !== BdPhone::mask($phone)) {
                return 'a phone is added on the page Alarm phones, where a code proves it';
            }
        }

        return count(array_unique(array_column($value, 'proof'))) === count($value) ? null : 'holds one phone twice';
    }
}
