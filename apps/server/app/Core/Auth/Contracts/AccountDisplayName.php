<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * The name a page shows for the signed-in account (plan-WP-07 decision 34, R9): the display name its account kind's
 * resolver gives, else the masked phone. Never the full phone.
 *
 * Bound once, in CoreServiceProvider, to `Auth\KindRoutedDisplayName` (shared base of WP-08 and WP-09): a module
 * adds names for its account kind with the `DisplayNamesForKind::TAG` tag and never binds this contract.
 */
interface AccountDisplayName
{
    public function for(User $user): string;
}
