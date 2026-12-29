<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

use App\Modules\Foundation\Support\PermissionKeys;

/**
 * The two things an admin can do for a doctor who cannot sign in any more (plan-WP-11 decision 50). The value is the end of
 * the audit action and the beginning of the two columns of the mark on `doctors`.
 */
enum RecoveryStep: string
{
    case Phone = 'phone_changed';
    case SecondStep = 'second_step_reset';

    public function other(): self
    {
        return $this === self::Phone ? self::SecondStep : self::Phone;
    }

    public function key(): string
    {
        return $this === self::Phone ? PermissionKeys::ROLES_MANAGE : PermissionKeys::SECOND_STEP_RESET;
    }

    public function auditAction(): string
    {
        return "doctor.{$this->value}";
    }
}
