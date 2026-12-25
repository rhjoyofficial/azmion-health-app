<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Directory\DoctorIdentityCheck;
use App\Models\User;

/** The answer for the health videos (plan-WP-23 decision 15): the rule of the doctor applications, asked and not copied. */
final class DoctorIdentityAdapter implements DoctorIdentityCheck
{
    public function __construct(private readonly NotSelfRule $rule) {}

    public function isSelf(User $user, string $doctorId): bool
    {
        return $this->rule->isSelf($user, $doctorId);
    }
}
