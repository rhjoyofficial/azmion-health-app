<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Audit\AuditActorReader;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Item 8 of the owner's decision B (lead's rule, 21 Dec 2026, after an automated security review). The sole-admin
 * exception of decision B rests on a count one admin can lower alone: lock another admin (a lock needs no second admin)
 * or take their ADM away (a removal needs no approval), grant admin power alone, then undo the first step. So a sole
 * admin may not grant admin power alone while they did either within the last `auth.admin_grant_cooldown_hours`.
 *
 * The facts come from the append-only audit trail (AuditActorReader; only Core\Audit reads it): the actor and the time
 * of their
 * - `account.locked` rows (LockAccount, from the staff page and from the app API) of an account with an ADM grant not
 *   ended before the lock. The app never deletes a grant row (a revoke sets revoked_at), so this is "held ADM at the
 *   time", widened to a grant given after the lock: that only ever refuses more, and it needs no clock comparison
 *   across tables;
 * - `user_role.revoked` rows (RevokeRole, through SetStaffRoles) of a grant of ADM (the grant row names the role).
 * The actor of an audit row is the signed-in user of the request (AuditContext): the admin who did it. user_roles has
 * no revoked_by, so the audit row is the only record of who took ADM away. Three small queries at most.
 */
final class AdminGrantCooling
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly AuditActorReader $trail,
    ) {}

    /** Did $adminId lock an admin account, or take ADM from an account, within the window? */
    public function loweredLately(string $adminId): bool
    {
        $since = $this->clock->now()->subHours($this->settings->int('auth.admin_grant_cooldown_hours'));
        $locks = [];
        $revokedGrants = [];
        foreach ($this->trail->since($adminId, ['account.locked', 'user_role.revoked'], $since) as $row) {
            if ($row['action'] === 'account.locked' && $row['subject_type'] === 'users') {
                $locks[] = $row;
            } elseif ($row['action'] === 'user_role.revoked' && $row['subject_type'] === 'user_roles') {
                $revokedGrants[] = $row['subject_id'];
            }
        }

        if ($revokedGrants !== [] && DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'ADM')->whereIn('user_roles.id', $revokedGrants)->exists()) {
            return true;
        }
        if ($locks === []) {
            return false;
        }

        $grants = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('roles.code', 'ADM')
            ->whereIn('user_roles.user_id', array_values(array_unique(array_column($locks, 'subject_id'))))
            ->get(['user_roles.user_id', 'user_roles.revoked_at']);
        foreach ($locks as $lock) {
            $at = CarbonImmutable::parse($lock['occurred_at']);
            foreach ($grants as $grant) {
                if (strtolower((string) $grant->user_id) === $lock['subject_id']
                    && ($grant->revoked_at === null || CarbonImmutable::parse((string) $grant->revoked_at)->greaterThan($at))) {
                    return true;
                }
            }
        }

        return false;
    }
}
