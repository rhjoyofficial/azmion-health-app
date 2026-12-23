<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** `schedule_exceptions.kind`. Only staff write `blocked`; only extra hours carry minutes and modes (decision 32). */
enum ExceptionKind: string
{
    case Leave = 'leave';
    case Break = 'break';
    case ExtraHours = 'extra_hours';
    case Blocked = 'blocked';
}
