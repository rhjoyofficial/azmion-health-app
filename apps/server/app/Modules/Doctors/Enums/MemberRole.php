<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** `duty_shift_members.role`, each with the role code a doctor must hold for that seat (decision 42). */
enum MemberRole: string
{
    case DutyDoctor = 'duty_doctor';
    case Supervisor = 'supervisor';

    public function roleCode(): string
    {
        return match ($this) {
            self::DutyDoctor => 'DUT',
            self::Supervisor => 'SUP',
        };
    }
}
