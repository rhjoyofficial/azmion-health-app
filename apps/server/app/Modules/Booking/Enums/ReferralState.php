<?php

declare(strict_types=1);

namespace App\Modules\Booking\Enums;

/** Where a referral stands now (Support\ReferralStates): its last day counts at once, and a booking that ended without a consult does not count. */
enum ReferralState: string
{
    /** The patient has not answered yet. */
    case Waiting = 'waiting';
    /** The patient said yes, and no time is booked. */
    case Agreed = 'agreed';
    /** A booking stands, paid or still to be paid. */
    case Booked = 'booked';
    case Declined = 'declined';
    case Expired = 'expired';
}
