<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Models\User;

/**
 * The numbers and the desk on the first page of the admin panel (plan-WP-24). Admin binds it; Foundation, whose page it is, may not name a
 * module above it.
 */
interface StaffHome
{
    /** @return array<string, mixed> `StaffHomeWork` of types/auth-pages.d.ts */
    public function for(User $staff): array;
}
