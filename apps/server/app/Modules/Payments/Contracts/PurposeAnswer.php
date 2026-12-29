<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** What a purpose says to a good payment (plan-WP-13 decision 13, S7 to S9). */
enum PurposeAnswer
{
    /** S7: it is given. The basket is paid. */
    case Given;

    /** S8: too late, and what was paid for now carries the debt; the money goes back from there. */
    case TooLateOwed;

    /** S8: cancelled before the money came, and what was paid for now carries the debt. */
    case CancelledOwed;

    /** S8 for something that carries no debt (a fee difference): the money goes back alone. */
    case TooLate;

    /** S9: it has had its answer before. The money goes back alone. */
    case Already;
}
