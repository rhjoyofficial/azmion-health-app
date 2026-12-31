<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** plan-WP-21 decision 17: nobody can pay for a chat with a doctor yet, so nobody can set a price for one. It goes when the paying is built. */
final class DoctorChatIsFree implements CrossSettingCheck
{
    private const string FEE = 'doctor_chat.fee_taka';

    public function keys(): array
    {
        return [self::FEE];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        return $value === 0 ? null : 'has to stay 0: a chat with a doctor cannot be paid yet';
    }
}
