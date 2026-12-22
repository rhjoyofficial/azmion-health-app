<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\StaffApprovals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The first admin's half of a guarded change to an ADMIN account (WP-09 security review 19 Dec, departure FIX-1):
 * a phone change (plan-WP-09 decision 54) or a second step reset (plan-WP-07 decision 16). The same checks as the
 * change itself (permission, fresh step-up, reason, staff or partner account, the actor an active admin as the
 * approval will ask (403 in the words of the change), never one's own, for a phone change a valid number that holds
 * no account of that kind), then a pending staff_approvals row and a notice to every other admin. Nothing on the
 * account changes; a second admin decides it (DecideStaffApproval). An account that holds no ADM needs no approval:
 * the controller calls the change directly.
 */
final class RequestStaffApproval
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly StaffApprovals $approvals,
    ) {}

    /** @throws AccessProblem|AuthProblem|AuthorizationException|ValidationException */
    public function phoneChange(User $actor, User $target, string $phone, string $reason): StaffApproval
    {
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason);
        $this->guard->staffTarget($target);
        // The approval runs the change as the requester, who must be an active admin then (ChangeStaffPhone): one who
        // is not now (a holder of the permission without ADM, possible only by SQL) is refused before any write, in the
        // same words, rather than leaving a request that can never be approved (follow-up 3).
        if (! $this->approvals->isActiveAdmin($actor->id)) {
            throw new AuthorizationException(Words::get('admin_access.forbidden.phone_change_needs_active_admin'));
        }
        if ($actor->id === $target->id) {
            throw new AccessProblem('cannot_change_own_phone', 403, 'phone');
        }
        $e164 = BdPhone::tryParse($phone) ?? throw new AccessProblem('phone_invalid', 422, 'phone');
        $hash = BlindIndex::of(BlindIndex::PHONE, $e164);
        $this->needsApproval($target);
        if (DB::table('users')->where('account_kind', $target->account_kind)->where('id', '<>', $target->id)
            ->where('phone_hash', Bytea::literal($hash))->exists()) {
            throw new AccessProblem('phone_in_use', 409, 'phone');
        }

        return $this->approvals->open($actor, $target, StaffApproval::PHONE_CHANGE, $hash, $e164, $reason);
    }

    /** @throws AccessProblem|AuthProblem|AuthorizationException|ValidationException */
    public function secondStepReset(User $actor, User $target, string $reason): StaffApproval
    {
        $reason = $this->guard->check($actor, PermissionKeys::SECOND_STEP_RESET, $reason);
        $this->guard->staffTarget($target);
        if (! $this->approvals->isActiveAdmin($actor->id)) {
            throw new AuthorizationException(Words::get('admin_access.forbidden.reset_needs_active_admin'));
        }
        if ($actor->id === $target->id) {
            throw new AuthorizationException('An admin never resets its own second step.');
        }
        $this->needsApproval($target);

        return $this->approvals->open($actor, $target, StaffApproval::SECOND_STEP_RESET, StaffApprovals::resetPayload($target->id), null, $reason);
    }

    /** Only an admin account's change (it holds or ever held ADM, whatever its status) waits for a second admin. */
    private function needsApproval(User $target): void
    {
        if (! $this->approvals->needsSecondAdmin($target->id)) {
            throw new AccessProblem('approval_not_needed', 409);
        }
    }
}
