<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\MoveDeciders;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Auth\Access\Response;

/**
 * Who may touch a SUPPORT number move (plan-WP-08 decisions 37 and 40). A move of the other method (both codes, WP-07) is
 * found by neither: it has its own flow. Whether a decision is still possible is not asked here but in the Actions, under
 * the row locks.
 */
final class PhoneChangeRequestPolicy extends BasePolicy
{
    public function __construct(private readonly PermissionSet $permissions) {}

    /** "This was not me": the owner of the account that would be moved, nobody else (404, a guessed id tells nothing). */
    public function object(User $user, PhoneChangeRequest $request): Response
    {
        return $this->isSupportMove($request) && $request->user_id === $user->id ? Response::allow() : $this->notFound();
    }

    /** Read it, see its photo, check, approve or refuse: operations or an admin, with `accounts.phone_move.approve`. */
    public function decide(User $user, PhoneChangeRequest $request): Response
    {
        if (! $user->can(MoveDeciders::KEY) || array_intersect(MoveDeciders::ROLES, $this->permissions->rolesFor($user)) === []) {
            return Response::deny();
        }

        return $this->isSupportMove($request) ? Response::allow() : $this->notFound();
    }

    private function isSupportMove(PhoneChangeRequest $request): bool
    {
        return $request->getAttribute('method') === 'support_check';
    }
}
