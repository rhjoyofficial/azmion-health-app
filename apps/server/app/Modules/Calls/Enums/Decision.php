<?php

declare(strict_types=1);

namespace App\Modules\Calls\Enums;

/** `call_sessions.decision`: the answer to "did the patient get enough?" (plan-WP-16 decision 17). */
enum Decision: string
{
    case Enough = 'enough';
    case NotEnough = 'not_enough';
    case CalledAgain = 'called_again';
    case Cancelled = 'cancelled';
    case ToOffice = 'to_office';
}
