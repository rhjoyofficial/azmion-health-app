<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** `duty_shifts.kind`, each with the setting that holds its hourly rate (duty_shifts_rate_key_check, decision 40). */
enum ShiftKind: string
{
    case InstantGp = 'instant_gp';
    case Speciality = 'speciality';
    case ChatReview = 'chat_review';

    public function rateSettingKey(): string
    {
        return match ($this) {
            self::InstantGp => 'shifts.rate.instant_gp_hour_taka',
            self::Speciality => 'shifts.rate.speciality_hour_taka',
            self::ChatReview => 'shifts.rate.chat_review_hour_taka',
        };
    }
}
