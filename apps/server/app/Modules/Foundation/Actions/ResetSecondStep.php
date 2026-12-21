<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\SecondAdminApproval;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffApprovals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An admin resets a lost second step of a staff, doctor or partner account (plan-WP-07 decision 16, R1, R7, R2):
 * - only an active ADM, never on its own account, always with a reason;
 * - when the target holds or ever held ADM (whatever its account status; verifier round 1 R1-H1, owner's decision A),
 *   a second active ADM (not the actor, not the target) approves for real (WP-09 security review 19 Dec, departure FIX-1): the request is a
 *   pending staff_approvals row, and this runs with the second admin's
 *   consent (SecondAdminApproval, made by DecideStaffApproval for the signed-in approver), which spends that row under
 *   the account lock; a phone change hands over the consent it has just spent for the same account;
 * - the PIN, the authenticator secret and the recovery codes are cleared, the method is back to `pin` with two-step
 *   on, and an enrolment window opens for 24 hours (`enrol_until`, `enrol_opened_by` = the actor; fixed in code by
 *   owner decision, R7): the target sets a new PIN at the next sign-in inside it, else "Ask an admin";
 * - every device session of the target is revoked (R2: tokens deleted, push and VoIP tokens cleared);
 * - `pin_reset` event, audit row with the reason, a notice to every active ADM.
 * Patients reset their own PIN by phone code (ResetPin); they are refused here. The button is WP-09's (AD-08).
 */
final class ResetSecondStep
{
    public const int ENROL_WINDOW_HOURS = 24;

    public function __construct(
        private readonly Clock $clock,
        private readonly SecondStepLock $lock,
        private readonly DeviceSessionRevoker $revoker,
        private readonly AuditLogger $audit,
        private readonly StaffApprovals $approvals,
    ) {}

    /** @throws AuthorizationException|ValidationException */
    public function handle(User $actor, User $target, string $reason, ?SecondAdminApproval $approval = null): void
    {
        $this->authorise($actor, $target, $reason, $approval);

        // Run again once when PostgreSQL ends it (R17). Everything it writes is read inside, under the lock, so a second
        // run starts from what is stored: a model loaded before it and saved in it would, after a rolled-back first run,
        // believe its values are stored and write nothing (verifier round 5, R5-L1: the old PIN stayed valid).
        DB::transaction(function () use ($actor, $target, $reason, $approval): void {
            $this->lock->lockUser($target->id);
            $account = User::query()->findOrFail($target->id);
            // Re-checked under the lock: the roles may have changed since the first look.
            $this->authorise($actor, $account, $reason, $approval);
            if ($approval !== null && $approval->action === StaffApproval::SECOND_STEP_RESET) {
                $this->approvals->spend($approval, StaffApproval::SECOND_STEP_RESET, $actor, $account, StaffApprovals::resetPayload($account->id));
            } elseif ($approval !== null && ! $this->approvals->spentPhoneChange($approval, $actor, $account)) {
                throw new AuthorizationException('This consent is for another change.');
            }

            $now = $this->clock->now();
            $account->forceFill(['pin_hash' => null, 'pin_reset_required' => false, 'pin_locked_until' => null])->save();

            $twoFactor = UserTwoFactor::query()->firstOrNew(['user_id' => $target->id]);
            $before = $twoFactor->exists ? ['method' => $twoFactor->method, 'enabled' => $twoFactor->enabled] : [];
            $twoFactor->forceFill([
                'method' => 'pin', 'secret_enc' => null, 'pending_secret_enc' => null, 'recovery_codes_enc' => null,
                'totp_last_step' => null, 'confirmed_at' => null,
                'enabled' => true, 'disabled_at' => null, 'disabled_reason' => null,
                'enrol_until' => $now->addHours(self::ENROL_WINDOW_HOURS), 'enrol_opened_by' => $actor->id,
            ])->save();

            $this->lock->event($target->id, 'pin_reset', null, $now);
            $revoked = $this->revoker->revokeAll($target->id, revokedBy: $actor->id);
            $this->audit->audit('two_factor.reset_by_admin', $twoFactor, $before, [
                'method' => 'pin', 'enabled' => true, 'secret_enc' => AuditLogger::CHANGED, 'pin_hash' => AuditLogger::CHANGED,
                'enrol_until' => $now->addHours(self::ENROL_WINDOW_HOURS), 'enrol_opened_by' => $actor->id,
                'approved_by_id' => $approval?->approver->id, 'devices_signed_out_count' => count($revoked),
            ], $reason);

            SecurityNotices::sendToAdminsAfterCommit('security.second_step_reset');
        }, 2);
        $target->refresh();
    }

    private function authorise(User $actor, User $target, string $reason, ?SecondAdminApproval $approval): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }
        if (! $this->approvals->isActiveAdmin($actor->id)) {
            // On an approval the actor is the requester, who may have been locked since asking (verifier round 3, R3-L1).
            throw new AuthorizationException(Words::get('admin_access.forbidden.reset_needs_active_admin'));
        }
        if ($actor->id === $target->id) {
            throw new AuthorizationException('An admin never resets its own second step.');
        }
        if ($target->account_kind === 'patient') {
            throw new AuthorizationException('A patient resets the PIN by phone code.');
        }
        // The target holds or ever held ADM, any account status (R1-H1, decision A): a second active admin approves.
        if ($this->approvals->needsSecondAdmin($target->id)) {
            $approver = $approval?->approver;
            if ($approver === null || in_array($approver->id, [$actor->id, $target->id], true) || ! $this->approvals->isActiveAdmin($approver->id)) {
                throw new AuthorizationException('Resetting an admin needs a second admin to approve.');
            }
        }
    }
}
