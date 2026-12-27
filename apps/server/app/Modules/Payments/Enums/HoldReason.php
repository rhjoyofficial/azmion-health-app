<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/** payments.hold_reason (plan-WP-13 decision 15) */
enum HoldReason: string
{
    /** The company calls it risky. The money is booked as owed; released or refused, by the clock at the latest. */
    case Risk = 'risk';

    /** Another amount or currency than ours. No entry, no clock, no release: only refused. */
    case Amount = 'amount';
    case Currency = 'currency';
}
