<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 2.1 `brand.support_phone` "phone format": digits in groups split by one space or hyphen, an optional leading
 * +, 3 to 15 digits in all (E.164 at most 15; Bangladesh hotlines can be short codes). A leading "Sample " marks a
 * sample value (spec/08 status: every default is a sample; the seeded "Sample 09600-000000" must stay valid).
 */
final class PhoneFormat implements CrossSettingCheck
{
    private const string SAMPLE_MARK = 'Sample ';

    /** The number of `brand.support_phone` to show to people outside: null while nobody has typed one, for a sample is no number to call. */
    public static function real(string $value): ?string
    {
        $phone = trim($value);

        return $phone === '' || str_starts_with($phone, self::SAMPLE_MARK) ? null : $phone;
    }

    public function keys(): array
    {
        return ['brand.support_phone'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $phone = str_starts_with($value, self::SAMPLE_MARK) ? substr($value, strlen(self::SAMPLE_MARK)) : $value;
        $digits = strlen((string) preg_replace('/\D/', '', $phone));

        return preg_match('/\A\+?\d+(?:[ -]\d+)*\z/', $phone) === 1 && $digits >= 3 && $digits <= 15
            ? null
            : 'must be a phone number: digits, optional leading +, groups split by a space or hyphen, 3 to 15 digits';
    }
}
