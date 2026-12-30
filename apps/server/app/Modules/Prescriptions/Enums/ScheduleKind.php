<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Enums;

/** `prescription_items.schedule_kind`: the seven ways of taking (plan-WP-17 decision 5). */
enum ScheduleKind: string
{
    case Marks = 'marks';
    case EveryDays = 'every_days';
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case EveryHours = 'every_hours';
    case AsNeeded = 'as_needed';
    case Once = 'once';

    /** Morning, noon and night with an amount each; the other kinds have one amount. */
    public function hasMarks(): bool
    {
        return in_array($this, [self::Marks, self::EveryDays, self::Weekly, self::Monthly], true);
    }

    /** These name a number of times beside the days (`times_total`). */
    public function countsTimes(): bool
    {
        return in_array($this, [self::EveryDays, self::Weekly, self::Monthly], true);
    }
}
