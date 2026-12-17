<?php

declare(strict_types=1);

namespace App\Modules\Education\Settings;

use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 section 4 check 15, CR-11: `videos.low_data_kbps` must be below the bitrate of the standard rendition, whose
 * height is `videos.standard_max_height`. No setting holds that bitrate: it is the fixed encoding ladder below
 * (plan-WP-05 decision 18 and open question 2; an encoding fact, not a business value). A height between two steps
 * encodes at the lower step. Registered by the Education module provider.
 */
final class LowDataBelowStandard implements CrossSettingCheck
{
    /** Standard rendition height (px) => bitrate (kbps). */
    public const array LADDER = [360 => 800, 480 => 1200, 720 => 2500, 1080 => 5000];

    private const string FIRST = 'videos.low_data_kbps';

    private const string SECOND = 'videos.standard_max_height';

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
        if (! is_int($first) || ! is_int($second)) {
            return null;
        }

        $standard = self::standardKbps($second);
        if ($standard === null || $first < $standard) {
            return null;
        }

        return "would make the low-data rendition ({$first} kbps) not below the standard one ({$second} px = {$standard} kbps)";
    }

    /** The ladder bitrate of the highest step at or below $height, or null below the lowest step. */
    public static function standardKbps(int $height): ?int
    {
        $kbps = null;
        foreach (self::LADDER as $step => $bitrate) {
            if ($step <= $height) {
                $kbps = $bitrate;
            }
        }

        return $kbps;
    }
}
