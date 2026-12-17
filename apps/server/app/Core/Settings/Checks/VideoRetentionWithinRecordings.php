<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** spec/08 section 4 check 2: `retention.recordings_video.years` must not exceed `retention.recordings.years`. */
final class VideoRetentionWithinRecordings implements CrossSettingCheck
{
    private const string FIRST = 'retention.recordings_video.years';

    private const string SECOND = 'retention.recordings.years';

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
        if (! is_int($first) || ! is_int($second) || $first <= $second) {
            return null;
        }

        return "would keep call video ({$first} years) longer than call audio ({$second} years)";
    }
}
