<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Auth\Contracts\SurfaceLanding;
use App\Models\User;

/**
 * Where a doctor login with no role goes on the console: to the own application (plan-WP-11 decision 4). Group A writes
 * the answer here together with the page; until then the home page decides as it does today.
 */
final class ApplicantLanding implements SurfaceLanding
{
    public function landingFor(User $user, string $surface): ?string
    {
        return null;
    }
}
