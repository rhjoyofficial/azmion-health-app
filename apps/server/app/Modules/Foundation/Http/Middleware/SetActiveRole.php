<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Middleware;

use App\Core\Audit\AuditContext;
use App\Core\Ui\SharedUiProps;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The active role of a signed-in web user (AD-03, plan-WP-07 decision 34). Keeps the session key `auth.active_role`
 * on a role the user still holds: the chosen one, else the first held role in the fixed order below, else the
 * user's first role code (a doctor, partner or patient login has its own). Names that role in the AuditContext.
 * It never touches the permissions: they are the union of every active role.
 */
final class SetActiveRole
{
    /** The default when a staff user has not picked one (decision 34). */
    public const array DEFAULT_ORDER = ['ADM', 'ML', 'FIN', 'OPS', 'CE', 'APR', 'HW'];

    public function __construct(private readonly PermissionSet $permissions, private readonly AuditContext $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && $request->hasSession()) {
            $held = $this->permissions->rolesFor($user);
            $chosen = $request->session()->get(SharedUiProps::ACTIVE_ROLE_SESSION_KEY);
            $active = is_string($chosen) && in_array($chosen, $held, true) ? $chosen : self::defaultOf($held);

            if ($active === null) {
                $request->session()->forget(SharedUiProps::ACTIVE_ROLE_SESSION_KEY);
            } elseif ($active !== $chosen) {
                $request->session()->put(SharedUiProps::ACTIVE_ROLE_SESSION_KEY, $active);
            }
            $this->audit->setActorRole($active);
        }

        return $next($request);
    }

    /** @param  list<string>  $held  sorted role codes */
    public static function defaultOf(array $held): ?string
    {
        foreach (self::DEFAULT_ORDER as $code) {
            if (in_array($code, $held, true)) {
                return $code;
            }
        }

        return $held[0] ?? null;
    }
}
