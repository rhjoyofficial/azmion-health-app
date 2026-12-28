<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

/** What the practice bank does with a refund (plan-WP-13 decision 24). "Taken" is never "done": only a later question tells the end. */
enum PracticeRefund: string
{
    /** Taken, and given back by the time it is asked. */
    case Refunded = 'refunded';
    /** Taken and then cancelled. The real bank does not say whether the patient has the money, so neither does this one. */
    case Cancelled = 'cancelled';
    /** Taken, and still on its way whenever it is asked. */
    case OnItsWay = 'on_its_way';
    /** Taken, but no answer comes back, then or later. */
    case NoAnswer = 'no_answer';
    /** The call got lost: the bank never heard of it. */
    case Lost = 'lost';
    /** The bank does not take it. */
    case Refused = 'refused';
}
