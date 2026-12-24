<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SentInvitations;
use App\Models\User;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use Illuminate\Support\Facades\DB;

/**
 * "Sign out all other devices" (plan-WP-07 decision 22, R2, R4), also used by the phone move (decision 38): every
 * live device session of the person except the one in use is revoked in one transaction, their tokens deleted at
 * once. One audit row on the account with the count. Returns the revoked ids.
 *
 * Who presses it has seen a device they do not know, so the invitations the account has sent end too (plan-WP-08 decision
 * 37). The phone move ends none: the person has proved both numbers. The user row first, then the invitations, then the
 * device rows: the order of LockAccount.
 */
final class SignOutOtherDevices
{
    public function __construct(
        private readonly DeviceSessionRevoker $revoker,
        private readonly SentInvitations $invitations,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<string> */
    public function handle(User $user, ?string $keepDeviceSessionId, bool $endInvitations = true): array
    {
        return DB::transaction(function () use ($user, $keepDeviceSessionId, $endInvitations): array {
            if ($endInvitations) {
                User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $this->invitations->endAll($user->id, SentInvitations::SIGNED_OUT_EVERYWHERE);
            }
            $revoked = $this->revoker->revokeAll($user->id, $keepDeviceSessionId, $user->id);
            $this->audit->audit('device_session.signed_out_others', $user, after: ['devices_signed_out_count' => count($revoked)]);

            return $revoked;
        }, 2);
    }
}
