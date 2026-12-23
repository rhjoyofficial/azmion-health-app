<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Auth\Contracts\SurfaceLanding;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;

/**
 * Where a doctor login with no role goes on the console: to the own application (plan-WP-11 decision 4). An applicant holds
 * no key, so the console home would answer 403. A doctor with a role, and every other login, lands as before.
 */
final class ApplicantLanding implements SurfaceLanding
{
    private const string APPLICATION = '/console/application';

    public function __construct(
        private readonly PermissionSet $permissions,
        private readonly OwnDoctor $own,
    ) {}

    public function landingFor(User $user, string $surface): ?string
    {
        if ($surface !== 'console' || $user->account_kind !== 'doctor' || $this->permissions->rolesFor($user) !== []) {
            return null;
        }

        return $this->own->of($user) === null ? null : self::APPLICATION;
    }
}
