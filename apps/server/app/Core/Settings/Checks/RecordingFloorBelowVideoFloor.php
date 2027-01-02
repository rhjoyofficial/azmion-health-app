<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** plan-WP-16 decision 25: `recordings.min_free_gb` lies below `videos.min_free_gb`, so on a full disk films stop before the recordings of calls do. */
final class RecordingFloorBelowVideoFloor implements CrossSettingCheck
{
    private const string FIRST = 'recordings.min_free_gb';

    private const string SECOND = 'videos.min_free_gb';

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
        if (! is_int($first) || ! is_int($second) || $first < $second) {
            return null;
        }

        return "would stop the recordings of calls ({$first} GB) before the health videos ({$second} GB)";
    }
}
