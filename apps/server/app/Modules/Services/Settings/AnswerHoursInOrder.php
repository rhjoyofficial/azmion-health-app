<?php

declare(strict_types=1);

namespace App\Modules\Services\Settings;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** A partner is reminded before its order ends (plan-WP-22 decision 14): `services.answer_hours` below `services.answer_max_hours`. */
final class AnswerHoursInOrder implements CrossSettingCheck
{
    private const string REMIND = 'services.answer_hours';

    private const string END = 'services.answer_max_hours';

    public function keys(): array
    {
        return [self::REMIND, self::END];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        $remind = $key === self::REMIND ? $value : $settings->int('services.answer_hours');
        $end = $key === self::END ? $value : $settings->int('services.answer_max_hours');

        return $remind < $end ? null : 'the reminder comes before the end: services.answer_hours must be below services.answer_max_hours';
    }
}
