<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;

/** The number beside "Critical value alerts" in the menu of the console, for doctors on duty and supervisors (plan-WP-18 decision 31). */
final readonly class OpenAlertCount
{
    public function __construct(private AlertDesk $desk) {}

    /** Null: the menu item is not for this login now. */
    public function for(User $user): ?int
    {
        $seat = $this->desk->seat($user);

        return $seat === null ? null : $this->desk->openFor($seat)->count();
    }
}
