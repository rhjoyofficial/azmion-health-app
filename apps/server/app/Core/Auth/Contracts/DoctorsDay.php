<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * What a doctor has to do today, for the home page of the console (plan-WP-19 decision 1). DoctorPortal binds it; unbound, the page
 * says that the person is signed in and nothing more (R9: Core and Foundation use no class of a module above them).
 */
interface DoctorsDay
{
    /** @return array<string, mixed>|null `WorkDay` of types/work-pages.d.ts; null for a login that has no such day */
    public function for(User $user): ?array;
}
