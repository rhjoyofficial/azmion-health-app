<?php

declare(strict_types=1);

namespace App\Modules\Education\Settings;

use App\Core\Settings\Checks\SettingPair;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * The two versions and the cover of the longest film must fit into the folder of the film cutter, which lies in memory and holds
 * 1 GB (plan-WP-23 decision 6). A length, height or bitrate that would not fit is refused when it is saved, not when the first
 * long film fails. Saving one of the three is held against every value the other two can take from then on.
 */
final class VersionsFitTheFolder implements CrossSettingCheck
{
    /** The size of the volume `films_out` (infra/local/compose.yaml). */
    public const int FOLDER_BYTES = 1024 ** 3;

    /** The largest picture the cutter may leave as cover. */
    public const int COVER_BYTES = 10 * 1024 ** 2;

    private const string MINUTES = 'videos.max_minutes';

    private const string HEIGHT = 'videos.standard_max_height';

    private const string LOW_DATA = 'videos.low_data_kbps';

    public function keys(): array
    {
        return [self::MINUTES, self::HEIGHT, self::LOW_DATA];
    }

    /** The largest a version may be, sound included (decision 8): its bitrate, 5 percent, and 500 KB for very short films. */
    public static function ceilingBytes(int $seconds, int $kbps): int
    {
        return intdiv($seconds * $kbps * 125 * 105, 100) + 500 * 1024;
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        [$first, $second] = array_values(array_diff($this->keys(), [$key]));
        foreach ($settings->valuesFrom($first, $effectiveFrom) as $one) {
            foreach ($settings->valuesFrom($second, $effectiveFrom) as $other) {
                $problem = $this->broken([$key => $value, $first => $one['value'], $second => $other['value']]);
                if ($problem !== null) {
                    return $problem.SettingPair::where($first, $one, $effectiveFrom).SettingPair::where($second, $other, $effectiveFrom);
                }
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $values */
    private function broken(array $values): ?string
    {
        [$minutes, $height, $lowData] = [$values[self::MINUTES], $values[self::HEIGHT], $values[self::LOW_DATA]];
        // Another check says that a value has the wrong type or lies below the lowest step.
        if (! is_int($minutes) || ! is_int($height) || ! is_int($lowData) || ($standard = LowDataBelowStandard::standardKbps($height)) === null) {
            return null;
        }
        $bytes = self::ceilingBytes($minutes * 60, $standard) + self::ceilingBytes($minutes * 60, $lowData) + self::COVER_BYTES;

        return $bytes <= self::FOLDER_BYTES ? null
            : sprintf('would need %d MB for the two versions of a film of %d minutes (%d px, %d kbps); the film cutter has %d MB',
                intdiv($bytes, 1024 ** 2), $minutes, $height, $lowData, intdiv(self::FOLDER_BYTES, 1024 ** 2));
    }
}
