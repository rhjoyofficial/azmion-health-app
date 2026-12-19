<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * The questions Foundation's sign-in flow asks the Accounts module without importing it (plan-WP-07 R9): is the
 * person's consent current (re-consent gate, decision 33), and may this phone open a new patient account (sign-up,
 * decision 6, R25, the number reuse block of decision 38). Bound to a fail-closed default until Accounts plugs in:
 * every consent counts as due, and no phone may register.
 */
interface SignInGates
{
    /** False sends the person to the re-consent step before any page (FR-ACC-08). */
    public function consentIsCurrent(User $user): bool;

    /** May a new patient account be opened for this phone (blind index, 32 raw bytes)? */
    public function mayRegister(string $phoneHash): bool;
}
