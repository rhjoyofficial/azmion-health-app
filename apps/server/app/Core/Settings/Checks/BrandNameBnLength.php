<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 2.1 `brand.name_bn`: empty (Bangla screens then show the English name) or 2 to 40 characters. The definition
 * holds the 40 maximum; a text definition cannot say "empty or at least 2", so the floor lives here.
 */
final class BrandNameBnLength implements CrossSettingCheck
{
    public function keys(): array
    {
        return ['brand.name_bn'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        if (trim($value) === '') {
            return 'must be empty or a real name, not only spaces';
        }

        $length = mb_strlen($value);

        return $length >= 2 && $length <= 40 ? null : 'must be empty, or 2 to 40 characters long';
    }
}
