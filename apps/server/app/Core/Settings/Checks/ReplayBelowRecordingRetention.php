<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** spec/08 section 4 check 1: `recordings.patient_replay_days` must be shorter than `retention.recordings.years` x 365. */
final class ReplayBelowRecordingRetention implements CrossSettingCheck
{
    private const string FIRST = 'recordings.patient_replay_days';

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
        if (! is_int($first) || ! is_int($second) || $first < $second * 365) {
            return null;
        }

        return "would let patients replay for {$first} days, not shorter than the recording retention ({$second} years = "
            .($second * 365).' days)';
    }
}
