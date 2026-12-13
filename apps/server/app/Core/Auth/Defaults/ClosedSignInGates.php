<?php

declare(strict_types=1);

namespace App\Core\Auth\Defaults;

use App\Core\Auth\Contracts\SignInGates;
use App\Models\User;

/** Fail closed (plan-WP-07 R9): consent always due, sign-up always refused, until Accounts binds the real gates. */
final class ClosedSignInGates implements SignInGates
{
    public function consentIsCurrent(User $user): bool
    {
        return false;
    }

    public function mayRegister(string $phoneHash): bool
    {
        return false;
    }
}
