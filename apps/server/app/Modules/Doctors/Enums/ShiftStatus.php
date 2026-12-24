<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** `duty_shifts.status` (decision 40). A shift is LIVE when it is published and planned or active: DutyShift::isLive(). */
enum ShiftStatus: string
{
    case Planned = 'planned';
    case Active = 'active';
    case Closed = 'closed';
    case Cancelled = 'cancelled';
}
