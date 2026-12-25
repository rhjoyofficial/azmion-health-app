<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * What a login may do for its own safety before it has any role: see and sign out the own devices, and change the own PIN
 * (which asks the old one). A doctor who applies has no role until the approval, and every new sign-in tells them to sign a
 * device out that they do not know (plan-WP-11 decision 4). Everybody else needs the key, as before; the two-step, the
 * authenticator, the recovery codes, the phone and the step-up keep the key for everybody.
 */
final class OwnLogin
{
    public const string DEVICES = 'own_login.devices';

    public const string PIN = 'own_login.pin';

    /** Each ability and the key that everybody with a role needs for it. */
    public const array KEYS = [self::DEVICES => PermissionKeys::DEVICES_MANAGE_OWN, self::PIN => PermissionKeys::SECURITY_MANAGE_OWN];

    public function __construct(private readonly PermissionSet $permissions) {}

    public static function define(): void
    {
        foreach (self::KEYS as $ability => $key) {
            Gate::define($ability, fn (User $user): bool => $user->can($key) || app(self::class)->isApplicant($user));
        }
    }

    /** A doctor login without any role. A login of another kind without a role was never let in by anybody. */
    public function isApplicant(User $user): bool
    {
        return $user->account_kind === 'doctor' && $this->permissions->rolesFor($user) === [];
    }
}
