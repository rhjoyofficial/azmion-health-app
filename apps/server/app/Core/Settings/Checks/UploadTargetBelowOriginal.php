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
    private const string TARGET = 'uploads.target_kb';

    private const string ORIGINAL = 'uploads.max_original_mb';

    public function keys(): array
    {
        return [self::TARGET, self::ORIGINAL];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        $targetKb = $key === self::TARGET ? $value : $settings->fresh(self::TARGET, $scope, $effectiveFrom);
        $originalMb = $key === self::ORIGINAL ? $value : $settings->fresh(self::ORIGINAL, $scope, $effectiveFrom);

        if (! is_int($targetKb) || ! is_int($originalMb) || $targetKb < $originalMb * 1024) {
            return null;
        }

        return "would leave the upload target ({$targetKb} KB) not below the largest original ({$originalMb} MB = "
            .($originalMb * 1024).' KB)';
    }
}
