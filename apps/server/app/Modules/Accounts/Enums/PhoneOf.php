<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Enums;

/** Whose number the office is given to call about a person (Support\WhoToCall). */
enum PhoneOf: string
{
    case Patient = 'patient';
    case Manager = 'manager';
    case Booker = 'booker';
}
