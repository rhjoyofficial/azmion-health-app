<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\TwoStepRoles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An admin resets a lost second step of a staff, doctor or partner account (plan-WP-07 decision 16, R1, R7, R2):
 * - only an active ADM, never on its own account, always with a reason;
 * - when the target holds ADM, a second active ADM (not the actor, not the target) approves;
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
        private readonly TwoStepRoles $roles,
        private readonly SecondStepLock $lock,
        private readonly DeviceSessionRevoker $revoker,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AuthorizationException|ValidationException */
    public function handle(User $actor, User $target, string $reason, ?User $approver = null): void
    {
        $this->authorise($actor, $target, $reason, $approver);

        DB::transaction(function () use ($actor, $target, $reason, $approver): void {
            $this->lock->lockUser($target->id);
            // Re-checked under the lock: the roles may have changed since the first look.
            $this->authorise($actor, $target, $reason, $approver);

            $now = $this->clock->now();
            $target->forceFill(['pin_hash' => null, 'pin_reset_required' => false, 'pin_locked_until' => null])->save();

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
                'approved_by_id' => $approver?->id, 'devices_signed_out_count' => count($revoked),
            ], $reason);

            foreach ($this->activeAdmins() as $admin) {
                // TODO(WP-07 group C): seed the template security.second_step_reset (bn, en; no name, no phone).
                SecurityNotices::sendAfterCommit($admin, 'security.second_step_reset');
            }
        }, 2);
    }

    private function authorise(User $actor, User $target, string $reason, ?User $approver): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }
        if (! $this->isAdmin($actor->id)) {
            throw new AuthorizationException('Only an admin resets a second step.');
        }
        if ($actor->id === $target->id) {
            throw new AuthorizationException('An admin never resets its own second step.');
        }
        if ($target->account_kind === 'patient') {
            throw new AuthorizationException('A patient resets the PIN by phone code.');
        }
        if ($this->isAdmin($target->id)) {
            if ($approver === null || in_array($approver->id, [$actor->id, $target->id], true) || ! $this->isAdmin($approver->id)) {
                throw new AuthorizationException('Resetting an admin needs a second admin to approve.');
            }
        }
    }

    private function isAdmin(string $userId): bool
    {
        return in_array('ADM', $this->roles->activeCodes($userId), true)
            && DB::table('users')->where('id', $userId)->where('status', 'active')->exists();
    }

    /** @return list<User> */
    private function activeAdmins(): array
    {
        return array_values(User::query()->where('status', 'active')
            ->whereIn('id', DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')->select('user_roles.user_id'))
            ->get()->all());
    }
}
