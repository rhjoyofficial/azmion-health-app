<?php

declare(strict_types=1);

namespace App\Core\Notify;

/** What the quiet hours do to the SMS of a notice (plan-WP-15 decision 10, the column "held at night"). */
enum NoticeNight
{
    /** It cannot wait, or they have just done it themselves, or they chose the hour. */
    case Goes;

    case Held;

    /** Held, unless the consult (`valid_until` of the row) is before 12:00 of the day on which the quiet hours end. */
    case GoesForTheMorning;
}
