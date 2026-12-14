<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Support\ActiveAdmins;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TwoStepForcer;
use Illuminate\Support\Facades\DB;

/**
 * Revokes a role (plan-WP-07 decision 19 with R17): the no-op UPDATE of the user row first, `revoked_at` on every
 * active grant of that role code (optionally of one scope), then TwoStepForcer keeps `users.two_factor_required`
 * right and turns two-step back on when the user is left with no active role (R17: no role may not have it off;
 * otherwise the COMMIT would be refused by the backstop). Audited per grant. Returns how many grants ended.
 * ADM is never taken from the last active admin (409 `last_admin`, nothing written; B-V6): a revoke of ADM first takes
 * the row locks of every active-ADM holder in id order (ActiveAdmins, as LockAccount), so two revokes at once leave one.
 * Who may call it: as GrantRole (WP-09's route, the console).
 */
final class RevokeRole
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SecondStepLock $lock,
        private readonly ActiveAdmins $admins,
        private readonly TwoStepForcer $forcer,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AuthProblem last_admin */
    public function handle(User $user, string $roleCode, ?string $scopeType = null, ?string $scopeId = null): int
    {
        return DB::transaction(function () use ($user, $roleCode, $scopeType, $scopeId): int {
            if ($roleCode === 'ADM') {
                $this->admins->lockAll();
            }
            $this->lock->lockUser($user->id);

            $grants = UserRole::query()
                ->where('user_id', $user->id)
                ->whereNull('revoked_at')
                ->whereHas('role', fn ($role) => $role->where('code', $roleCode))
                ->when($scopeType !== null, fn ($query) => $query->where('scope_type', $scopeType)->where('scope_id', $scopeId))
                ->get();

            if ($roleCode === 'ADM' && $grants->isNotEmpty() && $this->removesLastAdmin($user->id, $grants->modelKeys())) {
                throw new AuthProblem('last_admin', 409);
            }

            $now = $this->clock->now();
            foreach ($grants as $grant) {
                $grant->forceFill(['revoked_at' => $now])->save();
                $this->audit->audit('user_role.revoked', $grant, after: ['revoked_at' => $now]);
            }
            $this->forcer->apply($user);

            return $grants->count();
        }, 2);
    }

    /**
     * True when ending these ADM grants leaves no active admin: the user is active, keeps no other active ADM grant
     * (another scope), and no other active user holds ADM. Read after the locks, so a change that committed first counts.
     *
     * @param  array<int, int|string>  $endingGrantIds
     */
    private function removesLastAdmin(string $userId, array $endingGrantIds): bool
    {
        if (DB::table('users')->where('id', $userId)->value('status') !== 'active') {
            return false;
        }
        $keepsAdm = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $userId)->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')
            ->whereNotIn('user_roles.id', $endingGrantIds)->exists();

        return ! $keepsAdm && $this->admins->othersThan($userId) === 0;
    }
}
