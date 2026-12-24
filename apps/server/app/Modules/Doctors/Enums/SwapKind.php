<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** `duty_shift_swap_requests.kind` (plan-WP-11 decision 45): hand the seat to a named colleague, or give it up. */
enum SwapKind: string
{
    case Swap = 'swap';
    case GiveUp = 'give_up';
}
