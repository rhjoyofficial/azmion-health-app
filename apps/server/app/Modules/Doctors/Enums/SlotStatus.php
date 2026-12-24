<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** `slots.status`. Held and booked belong to a patient: WP-11 never changes such a row but for its release mark. */
enum SlotStatus: string
{
    case Open = 'open';
    case Held = 'held';
    case Booked = 'booked';
    case Blocked = 'blocked';
    case Void = 'void';
}
