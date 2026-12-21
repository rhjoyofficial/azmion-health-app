<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use Illuminate\Support\Facades\DB;

/**
 * The last-admin rule shared by LockAccount and RevokeRole (plan-WP-07 decision 30, R16; C4, B-V6): the system never
 * loses its last active admin. A change that could remove an admin first takes the row locks of every active-ADM
 * holder in id order (the one lock order, no-op UPDATEs through SecondStepLock::lockUser()), so a second change waits
 * and then counts the first one's result; at REPEATABLE READ the waiter gets a serialization error and its
 * DB::transaction($work, 2) runs again on a fresh snapshot.
 */
final class ActiveAdmins
{
    public function __construct(private readonly SecondStepLock $lock) {}

    /** Takes the row locks of every user holding an active ADM grant, in id order. */
    public function lockAll(): void
    {
        foreach ($this->ids() as $adminId) {
            $this->lock->lockUser($adminId);
        }
    }

    /** @return list<string> every user holding an active ADM grant, in id order */
    public function ids(): array
    {
        /** @var list<string> $ids */
        $ids = DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')
            ->distinct()->orderBy('user_roles.user_id')->pluck('user_roles.user_id')
            ->map(fn (mixed $id): string => (string) $id)->all();

        return $ids;
    }

    /**
     * Admins other than $exceptUserIds who can sign in today (plan-WP-09 decision 36, review R6): the account is active,
     * holds an active ADM grant AND has an enrolled second step (enabled, no open enrolment window, a factor on file:
     * the PIN for method pin, the secret for totp). An ADM holder who never enrolled, or whose second step was just
     * reset, does not count, so the real last admin cannot be revoked or locked on the strength of one. A roles save
     * that gives admin power asks it without the actor and the target (the owner's decision B: who could approve it).
     */
    public function othersThan(string ...$exceptUserIds): int
    {
        return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('users', 'users.id', '=', 'user_roles.user_id')
            ->join('user_two_factor', 'user_two_factor.user_id', '=', 'users.id')
            ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')
            ->where('users.status', 'active')->whereNotIn('users.id', $exceptUserIds)
            ->where('user_two_factor.enabled', true)->whereNull('user_two_factor.enrol_until')
            ->where(fn ($factor) => $factor
                ->where(fn ($pin) => $pin->where('user_two_factor.method', 'pin')->whereNotNull('users.pin_hash'))
                ->orWhere(fn ($totp) => $totp->where('user_two_factor.method', 'totp')->whereNotNull('user_two_factor.secret_enc')))
            ->distinct()->count('users.id');
    }
}
