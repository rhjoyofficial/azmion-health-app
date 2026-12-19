<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecondAdminApproval;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffApprovals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The second admin's half (WP-09 security review 19 Dec, departure FIX-1). The signed-in admin, from their own session
 * with their own fresh step-up and the permission of the change, approves or refuses a pending request; the requester
 * cancels their own. Never the requester (403 cannot_approve_own_request) and never the account the change is about
 * (403 cannot_approve_own_account) decide it.
 *
 * Approve: one transaction (run again once on a serialization failure), the request row locked first; then the real
 * Action (ChangeStaffPhone or ResetSecondStep) runs as the requester with this admin's consent, under its own locks,
 * and spends the request only when it still matches (pending, not expired, the same change, the account still ADM,
 * the number still free). Any refusal rolls the whole of it back, the request included. An expired request is closed
 * as expired (that commits) and answers 409 approval_expired.
 */
final class DecideStaffApproval
{
    public function __construct(
        private readonly StaffApprovals $approvals,
        private readonly ChangeStaffPhone $changePhone,
        private readonly ResetSecondStep $reset,
    ) {}

    /** @throws AccessProblem|AuthProblem|AuthorizationException */
    public function approve(User $approver, StaffApproval $approval): void
    {
        $this->mayDecide($approver, $approval);

        DB::transaction(function () use ($approver, $approval): void {
            $locked = $this->lockOpen($approval);
            $requester = User::query()->findOrFail($locked->requested_by);
            $target = User::query()->findOrFail($locked->target_user_id);
            $consent = new SecondAdminApproval($locked->id, $approver, $locked->action);

            if ($locked->action === StaffApproval::PHONE_CHANGE) {
                $this->changePhone->handle($requester, $target, (string) $locked->new_phone_enc, $locked->reason, $consent);
            } else {
                $this->reset->handle($requester, $target, $locked->reason, $consent);
            }
        }, 2);
    }

    /** @throws AccessProblem|AuthProblem|AuthorizationException */
    public function refuse(User $approver, StaffApproval $approval): void
    {
        $this->mayDecide($approver, $approval);

        DB::transaction(function () use ($approver, $approval): void {
            $locked = $this->lockOpen($approval);
            $this->approvals->close($locked, 'refused', $approver);
            $requester = User::query()->find($locked->requested_by);
            if ($requester !== null) {
                SecurityNotices::sendAfterCommit($requester, 'security.staff_approval_refused');
            }
        }, 2);
    }

    /** The requester takes back their own request. @throws AccessProblem */
    public function cancel(User $requester, StaffApproval $approval): void
    {
        if ($approval->requested_by !== $requester->id) {
            throw new AccessProblem('not_your_request', 403);
        }

        DB::transaction(function () use ($requester, $approval): void {
            $locked = StaffApproval::query()->whereKey($approval->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                throw new AccessProblem('approval_not_open', 409);
            }
            $this->approvals->close($locked, 'cancelled', $requester);
        }, 2);
    }

    /** Who may decide: the change's permission, a fresh step-up, an active admin, neither the requester nor the account. */
    private function mayDecide(User $approver, StaffApproval $approval): void
    {
        $permission = $approval->action === StaffApproval::PHONE_CHANGE ? PermissionKeys::ROLES_MANAGE : PermissionKeys::SECOND_STEP_RESET;
        if (! in_array($permission, app(PermissionLookup::class)->permissionsFor($approver), true) || ! $this->approvals->isAdmin($approver->id)) {
            throw new AuthorizationException("Approving this needs an active admin with {$permission}.");
        }
        if ($approver->id === $approval->requested_by) {
            throw new AccessProblem('cannot_approve_own_request', 403);
        }
        if ($approver->id === $approval->target_user_id) {
            throw new AccessProblem('cannot_approve_own_account', 403);
        }
        if (! app(StepUpGate::class)->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }
        if ($approval->status === 'pending' && $this->approvals->isExpired($approval)) {
            DB::transaction(function () use ($approval): void {
                $locked = StaffApproval::query()->whereKey($approval->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === 'pending') {
                    $this->approvals->close($locked, 'expired', null);
                }
            }, 2);
            throw new AccessProblem('approval_expired', 409);
        }
    }

    /** The request row, locked, still pending and not expired (re-read under the lock: another admin may have decided). */
    private function lockOpen(StaffApproval $approval): StaffApproval
    {
        $locked = StaffApproval::query()->whereKey($approval->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== 'pending') {
            throw new AccessProblem('approval_not_open', 409);
        }
        if ($this->approvals->isExpired($locked)) {
            throw new AccessProblem('approval_expired', 409);
        }

        return $locked;
    }
}
