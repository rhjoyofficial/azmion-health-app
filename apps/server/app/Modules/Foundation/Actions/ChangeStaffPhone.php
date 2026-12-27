<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Models\StaffAccount;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\ActiveAdmins;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecondAdminApproval;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffApprovals;
use App\Modules\Foundation\Support\StaffEnrolment;
use App\Modules\Foundation\Support\StaffTexts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A staff member's phone number after a lost SIM (plan-WP-09 decision 54, POST /admin/staff/{user}/phone): ADM
 * (foundation.roles.manage), a fresh step-up, a reason; staff and partner accounts only, never one's own
 * (cannot_change_own_phone, 403). The new number through BdPhone (phone_invalid); refused when it holds an account of
 * that kind (phone_in_use, 409). When the target holds or ever held ADM, whatever its account status (StaffApprovals::
 * needsSecondAdmin; verifier round 1 R1-H1, owner's decision A), a second active admin (not the actor, not the
 * target) approves for real (WP-09 security review 19 Dec, departure FIX-1): the first admin's request is only a
 * pending staff_approvals row (RequestStaffApproval), and this Action runs when the second admin approves it
 * (DecideStaffApproval), with that admin's consent, which spends the pending row under the locks below; without a
 * consent an admin's number is refused (approver_required, 403).
 *
 * One transaction under the target's row lock (and every admin row first when the target holds ADM now): the last
 * enrolled admin is never left out (last_admin, 409); the number still free; the actor is an active admin
 * (StaffApprovals::isActiveAdmin; on an approval the requester, who may have been locked since asking: 403 in words of
 * a phone change, all of it rolled back; verifier round 3, R3-L1); the new number; every open ticket of the account
 * spent, as a staff lock spends them (PR #17, ConsumeTicket::voidAll); then ResetSecondStep on the same path a reset
 * takes, which signs out every device and opens a new 24 hour enrolment window. Audit `staff.phone_changed` with both
 * numbers masked to their last three digits. After commit: a text to the OLD number and one to the NEW, a notice to
 * every admin.
 */
final class ChangeStaffPhone
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly ActiveAdmins $admins,
        private readonly StaffEnrolment $enrolment,
        private readonly SecondStepLock $lock,
        private readonly ConsumeTicket $tickets,
        private readonly ResetSecondStep $reset,
        private readonly AuditLogger $audit,
        private readonly StaffApprovals $approvals,
    ) {}

    /** @throws AccessProblem|AuthProblem|AuthorizationException */
    public function handle(User $actor, User $target, string $phone, string $reason, ?SecondAdminApproval $approval = null): void
    {
        // On an approval the actor is the requester: one whose ADM was revoked since asking no longer holds the
        // permission, and is answered in the words of a phone change, as a locked one is below (follow-up 1, R3C-L1).
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason,
            refusal: $approval === null ? null : 'admin_access.forbidden.phone_change_needs_active_admin');
        $this->guard->staffTarget($target);
        if ($actor->id === $target->id) {
            throw new AccessProblem('cannot_change_own_phone', 403, 'phone');
        }
        $e164 = BdPhone::tryParse($phone) ?? throw new AccessProblem('phone_invalid', 422, 'phone');
        $hash = BlindIndex::of(BlindIndex::PHONE, $e164);
        $this->checkApprover($actor, $target, $approval);
        if ($this->phoneInUse($target, $hash)) {
            throw new AccessProblem('phone_in_use', 409, 'phone');
        }

        try {
            DB::transaction(function () use ($actor, $target, $e164, $hash, $reason, $approval): void {
                // Every admin row first when the target holds ADM now, whatever its status (the one lock order). Only the
                // last-admin rule below needs those locks, and it counts only accounts holding ADM now (decision 36): a
                // former admin's change still waits for a second admin (needsSecondAdmin) but takes no admin lock.
                if ($this->approvals->holdsAdm($target->id)) {
                    $this->admins->lockAll();
                }
                $this->lock->lockUser($target->id);
                $account = User::query()->findOrFail($target->id);
                // Re-checked under the locks: the roles may have changed since the first look.
                $this->checkApprover($actor, $account, $approval);
                if ($approval !== null) {
                    // The second admin's consent, spent under the locks: the same request, change and account.
                    $this->approvals->spend($approval, StaffApproval::PHONE_CHANGE, $actor, $account, $hash);
                }
                // The last-admin rule (decision 36): only a usable admin (active, ADM, enrolled) can be the last one.
                if ($this->approvals->isActiveAdmin($account->id) && $this->enrolment->isEnrolled($account->id) && $this->admins->othersThan($account->id) === 0) {
                    throw new AuthProblem('last_admin', 409);
                }
                if ($this->phoneInUse($account, $hash)) {
                    throw new AccessProblem('phone_in_use', 409, 'phone');
                }
                // The actor is an active admin; on an approval that is the requester, who may have been locked since
                // asking (verifier round 3, R3-L1). Asked at the point where ResetSecondStep below asked it before, so
                // every earlier answer (last_admin, phone_in_use) keeps its order, now in words of a phone change.
                // Before the account's first write; the spend above rolls back with the refusal.
                if (! $this->approvals->isActiveAdmin($actor->id)) {
                    throw new AuthorizationException(Words::get('admin_access.forbidden.phone_change_needs_active_admin'));
                }

                $old = is_string($account->phone_enc) ? $account->phone_enc : null;
                $account->forceFill(['phone_enc' => $e164, 'phone_hash' => $hash])->save();
                $this->tickets->voidAll($account->id);
                $this->reset->handle($actor, $account, $reason, $approval);
                $this->audit->audit('staff.phone_changed', StaffAccount::subject($account->id), [], [
                    'old_phone_masked' => $old === null ? null : BdPhone::mask($old), 'new_phone_masked' => BdPhone::mask($e164),
                ], $reason);

                $values = ['hours' => ResetSecondStep::ENROL_WINDOW_HOURS, 'link' => StaffTexts::signInLink()];
                if ($old !== null && $old !== $e164) {
                    StaffTexts::sendAfterCommit($account, $old, StaffTexts::PHONE_CHANGED_OLD, $values);
                }
                StaffTexts::sendAfterCommit($account, $e164, StaffTexts::PHONE_CHANGED_NEW, $values);
                SecurityNotices::sendToAdminsAfterCommit('security.staff_phone_changed');
                SecurityNotices::sendAfterCommit($account, 'security.staff_own_phone_changed');
            }, 2);
        } catch (QueryException $e) {
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'users_phone_hash_kind_unique')) {
                throw new AccessProblem('phone_in_use', 409, 'phone');
            }
            throw $e;
        }
        $target->refresh();
    }

    /**
     * An admin's number (the account holds or ever held ADM, whatever its status) changes only with a second active
     * admin's consent, as a second step reset does.
     */
    private function checkApprover(User $actor, User $target, ?SecondAdminApproval $approval): void
    {
        if (! $this->approvals->needsSecondAdmin($target->id)) {
            return;
        }
        $approver = $approval?->approver;
        if ($approver === null || $approval->action !== StaffApproval::PHONE_CHANGE
            || in_array($approver->id, [$actor->id, $target->id], true) || ! $this->approvals->isActiveAdmin($approver->id)) {
            throw new AccessProblem('approver_required', 403);
        }
    }

    private function phoneInUse(User $target, string $hash): bool
    {
        return DB::table('users')->where('account_kind', $target->account_kind)->where('id', '<>', $target->id)
            ->where('phone_hash', Bytea::literal($hash))->exists();
    }
}
