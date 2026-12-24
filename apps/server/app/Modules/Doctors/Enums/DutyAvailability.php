<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** `duty_shift_members.availability` (decision 43). The doctor sees three states; Busy is set only by the system. */
enum DutyAvailability: string
{
    case Off = 'off';
    case Available = 'available';
    case Away = 'away';
    case Busy = 'busy';
}
