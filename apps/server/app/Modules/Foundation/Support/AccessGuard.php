<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Ids\SystemActor;
use App\Core\Ui\Words;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The three checks every write of the role editor and the staff pages makes itself, whatever route or console called
 * it (plan-WP-09, security by default): the actor holds the permission, a reason is written, and (where the plan says
 * STEP) the actor's step-up is fresh (plan-WP-07 decision 31). The routes check the same with `can:` and `step_up`.
 */
final class AccessGuard
{
    public const int REASON_MAX = 500;

    /** @var list<string> */
    public const array STAFF_KINDS = ['staff', 'partner'];

    /**
     * Returns the reason, trimmed.
     *
     * $refusal: the words key of the 403 when the actor lacks $permission, for an Action that runs again as the
     * requester when a second admin approves (DecideStaffApproval). Such a requester lost ADM since asking (only ADM
     * holds foundation.roles.manage), so the answer names the change, in bn and en, instead of the sentence below
     * (WP-09 follow-up 1, R3C-L1). The same AuthorizationException and 403 either way; null on the normal path.
     *
     * @throws AuthorizationException|ValidationException|AuthProblem
     */
    public function check(User $actor, string $permission, string $reason, bool $stepUp = true, ?string $refusal = null): string
    {
        if (! in_array($permission, app(PermissionLookup::class)->permissionsFor($actor), true)) {
            throw new AuthorizationException($refusal === null ? "This needs {$permission}." : Words::get($refusal));
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::REASON_MAX) {
            throw ValidationException::withMessages(['reason' => 'A reason of 1 to 500 characters is required.']);
        }
        if ($stepUp && ! app(StepUpGate::class)->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }

        return $reason;
    }

    /**
     * The staff pages act on staff and partner accounts only (plan-WP-09 decision 38): any other account is 404, as
     * the route binding answers it.
     */
    public function staffTarget(User $target): void
    {
        if (! in_array($target->account_kind, self::STAFF_KINDS, true) || $target->id === SystemActor::ID) {
            abort(404);
        }
    }

    /**
     * The accounts the staff pages list and bind: staff and partner kinds, without the system actor (a locked staff
     * row that jobs and seeders write as, plan-WP-03 decision 7; it can never sign in and is nobody's colleague).
     *
     * @return Builder<User>
     */
    public static function staffAccounts(): Builder
    {
        return User::query()->whereIn('users.account_kind', self::STAFF_KINDS)->whereKeyNot(SystemActor::ID);
    }
}
