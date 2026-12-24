<?php

declare(strict_types=1);

namespace App\Core\Directory;

use App\Models\User;

/** The answer until a module binds DoctorIdentityCheck. It closes the door: who might be the doctor may not decide. */
final class EverybodyIsTheDoctor implements DoctorIdentityCheck
{
    public function isSelf(User $user, string $doctorId): bool
    {
        return true;
    }
}
