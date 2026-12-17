<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 2.10 `app.min_version` "semantic versions": for each app (patient, doctor) and each platform (android, ios)
 * a MAJOR.MINOR.PATCH version without leading zeros. Unknown apps or platforms are refused (a typo would never apply).
 */
final class SemanticVersions implements CrossSettingCheck
{
    private const array APPS = ['patient', 'doctor'];

    private const array PLATFORMS = ['android', 'ios'];

    public function keys(): array
    {
        return ['app.min_version'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (! is_array($value)) {
            return null;
        }

        foreach ($value as $app => $platforms) {
            if (! in_array($app, self::APPS, true)) {
                return "holds the unknown app {$app}; apps: ".implode(', ', self::APPS);
            }
            if (! is_array($platforms) || array_diff(self::PLATFORMS, array_keys($platforms)) !== []
                || array_diff(array_keys($platforms), self::PLATFORMS) !== []) {
                return "{$app} must name exactly the platforms ".implode(' and ', self::PLATFORMS);
            }
            foreach ($platforms as $platform => $version) {
                if (! is_string($version) || ! self::isVersion($version)) {
                    return "{$app}.{$platform} must be a version like 1.2.3";
                }
            }
        }

        return null;
    }

    public static function isVersion(string $version): bool
    {
        return preg_match('/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\z/', $version) === 1;
    }
}
