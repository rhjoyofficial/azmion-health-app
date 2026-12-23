<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** `duty_shift_swap_requests.status` (plan-WP-11 decision 45). Only an open request can change. */
enum SwapStatus: string
{
    case Open = 'open';
    case Approved = 'approved';
    case Declined = 'declined';
    case ColleagueDeclined = 'colleague_declined';
    case Withdrawn = 'withdrawn';
    case Closed = 'closed';
    case Expired = 'expired';
}
