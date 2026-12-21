<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Phone\BdPhone;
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
 * Action (ChangeStaffPhone, ResetSecondStep, or SetStaffRoles for a role grant of the owner's decision B) runs as the
 * requester with this admin's consent, under its own locks, and spends the request only when it still matches
 * (pending, not expired, the same change, the account still ADM, the number still free; for a role grant the same
 * role set as at the request, else 409 approval_stale). The requester must still be an active admin: one locked, or no
 * longer ADM, since asking answers 403 in the words of the change, whatever the change (verifier round 3, R3-L1; a
 * revoked requester at the Action's permission check, follow-up 1, R3C-L1).
 * Any refusal rolls the whole of it back, the request included.
 * An expired request is closed as expired (that commits) and answers 409 approval_expired. A role grant is decided
 * with foundation.roles.manage, as a phone change; a second step reset with foundation.second_step.reset.
 *
 * A phone change also needs the full new number typed by the approver, who asked the staff member for it on a number
 * already known (security review finding on FIX-1: the pages show only the masked number, so a requester could put in
 * their own). Missing or unreadable: 422 approval_phone_required on `phone`. Under the lock its blind index is compared
 * with the request's payload hash; another number spends nothing, writes the audit row staff_approval.phone_mismatch
 * (without the number) and answers 422 approval_phone_mismatch on `phone`.
 */
final class DecideStaffApproval
{
    public function __construct(
        private readonly StaffApprovals $approvals,
        private readonly ChangeStaffPhone $changePhone,
        private readonly ResetSecondStep $reset,
        private readonly SetStaffRoles $setRoles,
    ) {}

    /** @throws AccessProblem|AuthProblem|AuthorizationException */
    public function approve(User $approver, StaffApproval $approval, ?string $typedPhone = null): void
    {
        $this->mayDecide($approver, $approval);

        $e164 = $typedPhone === null ? null : BdPhone::tryParse($typedPhone);
        $typedHash = $e164 === null ? null : BlindIndex::of(BlindIndex::PHONE, $e164);

        $matched = DB::transaction(function () use ($approver, $approval, $typedHash): bool {
            $locked = $this->lockOpen($approval);
            // After the request's own state, so a decided request still answers approval_not_open.
            if ($locked->action === StaffApproval::PHONE_CHANGE && $typedHash === null) {
                throw new AccessProblem('approval_phone_required', 422, 'phone');
            }
            if ($locked->action === StaffApproval::PHONE_CHANGE && ! hash_equals((string) $locked->payload_hash, (string) $typedHash)) {
                $this->approvals->recordPhoneMismatch($locked, $approver);

                return false;
            }
            $requester = User::query()->findOrFail($locked->requested_by);
            $target = User::query()->findOrFail($locked->target_user_id);
            $consent = new SecondAdminApproval($locked->id, $approver, $locked->action);

            if ($locked->action === StaffApproval::PHONE_CHANGE) {
                $this->changePhone->handle($requester, $target, (string) $locked->new_phone_enc, $locked->reason, $consent);
            } elseif ($locked->action === StaffApproval::ROLES_ADMIN_GRANT) {
                // The whole set as it was asked; SetStaffRoles checks the roles version bound in the request.
                $this->setRoles->handle($requester, $target, $locked->role_codes ?? [], null, $locked->reason, $consent);
            } else {
                $this->reset->handle($requester, $target, $locked->reason, $consent);
            }

            return true;
        }, 2);

        if (! $matched) {
            throw new AccessProblem('approval_phone_mismatch', 422, 'phone');
        }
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
        $permission = $approval->action === StaffApproval::SECOND_STEP_RESET ? PermissionKeys::SECOND_STEP_RESET : PermissionKeys::ROLES_MANAGE;
        if (! in_array($permission, app(PermissionLookup::class)->permissionsFor($approver), true) || ! $this->approvals->isActiveAdmin($approver->id)) {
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
