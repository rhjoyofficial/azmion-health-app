<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** Why an open swap request ended without an answer (plan-WP-11 decision 45): the words of `decided_reason`. */
enum SwapCloseReason: string
{
    case SeatRemoved = 'seat removed';
    case ShiftCancelled = 'shift cancelled';
    case DoctorLeft = 'doctor left';
}
