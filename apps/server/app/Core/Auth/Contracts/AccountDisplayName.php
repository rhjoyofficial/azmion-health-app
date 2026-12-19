<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * The name a page shows for the signed-in account (plan-WP-07 decision 34, R9): the own person's display name for
 * patient-side accounts (Accounts), the masked phone for staff until WP-09 adds staff names. Never the full phone.
 */
interface AccountDisplayName
{
    public function for(User $user): string;
}
