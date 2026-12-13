<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * spec/08 section 4 check 4: `queue.instant.max_wait_minutes` x 60 must be at least 3 x `queue.instant.accept_seconds`
 * (at least three doctors can be offered the patient before the refund).
 */
final class QueueWaitAllowsThreeOffers implements CrossSettingCheck
{
    private const int OFFERS = 3;

    private const string FIRST = 'queue.instant.max_wait_minutes';

    private const string SECOND = 'queue.instant.accept_seconds';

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
        if (! is_int($first) || ! is_int($second) || $first * 60 >= self::OFFERS * $second) {
            return null;
        }

        return "would let the instant queue wait ({$first} min = ".($first * 60).' s) end before '.self::OFFERS
            ." doctors were offered the patient ({$second} s each = ".(self::OFFERS * $second).' s)';
    }
}
