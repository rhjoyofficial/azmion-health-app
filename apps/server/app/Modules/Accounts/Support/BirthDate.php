<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** The birth date rules of a profile (plan-WP-08 decisions 5 and 13), on the Dhaka calendar day of the Clock. */
final class BirthDate
{
    public const int OLDEST_YEARS = 120;

    public function __construct(private readonly Clock $clock, private readonly SettingsService $settings) {}

    /** The age in full years today. */
    public function age(CarbonImmutable $birth): int
    {
        return max(0, (int) $this->day($birth)->diffInYears($this->today()));
    }

    /** At or over the age a person has their own account (`accounts.own_account_age`). */
    public function hasOwnAccountAge(CarbonImmutable $birth): bool
    {
        return $this->age($birth) >= $this->settings->int('accounts.own_account_age');
    }

    /** @throws ValidationException when the date is in the future or more than 120 years ago */
    public function assertPossible(CarbonImmutable $birth): void
    {
        $day = $this->day($birth);
        if ($day->greaterThan($this->today()) || $day->lessThan($this->today()->subYears(self::OLDEST_YEARS))) {
            throw ValidationException::withMessages(['birth_date' => Words::get('accounts_errors.birth_date_impossible')]);
        }
    }

    /** @throws ValidationException FR-ACC-05: a parent or guardian adds a younger person as a family member */
    public function assertOwnAccountAge(CarbonImmutable $birth): void
    {
        if (! $this->hasOwnAccountAge($birth)) {
            throw ValidationException::withMessages([
                'birth_date' => Words::get('auth_errors.too_young', ['years' => $this->settings->int('accounts.own_account_age')]),
            ]);
        }
    }

    private function today(): CarbonImmutable
    {
        return $this->day(DhakaTime::date($this->clock->now()));
    }

    private function day(CarbonImmutable|string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date instanceof CarbonImmutable ? $date->format('Y-m-d') : $date, 'UTC')->startOfDay();
    }
}
