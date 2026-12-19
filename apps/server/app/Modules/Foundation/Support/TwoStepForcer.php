<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\UserTwoFactor;
use Illuminate\Support\Facades\DB;

/**
 * Keeps two-step on where a role requires it (plan-WP-07 decision 19, R11, R17; plan-WP-03 decision 5): inside the
 * caller's transaction, AFTER the caller took the user row lock and changed the roles. Turns `user_two_factor.enabled`
 * back on (with the event, the audit row and the notice `security.two_step_forced_on`) when the user now holds a role
 * off the list or no role at all, and keeps `users.two_factor_required` equal to "holds a role off the list".
 * Used by GrantRole, RevokeRole and TwoStepRoleGuardJob.
 */
final class TwoStepForcer
{
    public function __construct(
        private readonly Clock $clock,
        private readonly TwoStepRoles $roles,
        private readonly SecondStepLock $lock,
        private readonly AuditLogger $audit,
    ) {}

    /** Returns true when two-step was turned back on. */
    public function apply(User $user): bool
    {
        $required = $this->roles->required($user->id);

        $current = (bool) DB::table('users')->where('id', $user->id)->value('two_factor_required');
        if ($current !== $required) {
            DB::update('UPDATE users SET two_factor_required = ?, updated_at = ? WHERE id = ?',
                [$required, $this->lock->time($this->clock->now()), $user->id]);
            $this->audit->audit('user.two_factor_required_changed', $user, ['two_factor_required' => $current], ['two_factor_required' => $required]);
        }

        if (! $required) {
            return false;
        }

        $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->first();
        if ($twoFactor === null || $twoFactor->enabled) {
            return false;
        }

        $twoFactor->forceFill(['enabled' => true, 'disabled_at' => null, 'disabled_reason' => null])->save();
        $this->lock->event($user->id, 'two_step_on', null);
        $this->audit->audit('two_factor.forced_on', $twoFactor, ['enabled' => false], ['enabled' => true], 'Required by a role');
        SecurityNotices::sendAfterCommit($user, 'security.two_step_forced_on');

        return true;
    }
}
