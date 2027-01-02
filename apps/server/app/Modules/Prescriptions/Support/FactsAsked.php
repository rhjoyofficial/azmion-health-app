<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Settings\SettingsService;

/** Which of the facts are asked for this patient (plan-WP-17 decision 7): by age and sex, with the ages of the medical lead's settings. */
final readonly class FactsAsked
{
    public function __construct(public bool $age, public bool $pregnancy, public bool $weight) {}

    /**
     * @param  int|null  $profileAge  of the profile; null: it has no birth date, so the doctor asks
     * @param  int|null  $toldAge  what the doctor was told then
     * @param  string|null  $sex  of the profile
     */
    public static function for(?int $profileAge, ?int $toldAge, ?string $sex, SettingsService $settings): self
    {
        $age = $profileAge ?? $toldAge;

        return new self(
            age: $profileAge === null,
            // An unknown sex is asked: a question too many hurts nobody.
            pregnancy: $sex !== 'male' && $age !== null && $age >= $settings->int('rx.pregnancy_from_age') && $age <= $settings->int('rx.pregnancy_to_age'),
            weight: $age !== null && $age < $settings->int('rx.weight_below_age'),
        );
    }
}
