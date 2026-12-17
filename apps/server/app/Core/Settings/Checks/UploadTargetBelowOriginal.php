<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** spec/08 section 4 check 5: `uploads.target_kb` must be below `uploads.max_original_mb` x 1024. */
final class UploadTargetBelowOriginal implements CrossSettingCheck
{
    private const string FIRST = 'uploads.target_kb';

    private const string SECOND = 'uploads.max_original_mb';

    public function keys(): array
    {
        return [self::FIRST, self::SECOND];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        return SettingPair::problem(self::FIRST, self::SECOND, $key, $value, $effectiveFrom, $settings, $this->broken(...));
    }

    private function broken(mixed $first, mixed $second): ?string
    {
        if (! is_int($first) || ! is_int($second) || $first < $second * 1024) {
            return null;
        }

        return "would leave the upload target ({$first} KB) not below the largest original ({$second} MB = "
            .($second * 1024).' KB)';
    }
}
