<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use Illuminate\Support\Facades\DB;

/**
 * "Sign out all other devices" (plan-WP-07 decision 22, R2, R4), also used by the phone move (decision 38): every
 * live device session of the person except the one in use is revoked in one transaction, their tokens deleted at
 * once. One audit row on the account with the count. Returns the revoked ids.
 */
final class SignOutOtherDevices
{
    public function __construct(
        private readonly DeviceSessionRevoker $revoker,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<string> */
    public function handle(User $user, ?string $keepDeviceSessionId): array
    {
        return DB::transaction(function () use ($user, $keepDeviceSessionId): array {
            $revoked = $this->revoker->revokeAll($user->id, $keepDeviceSessionId, $user->id);
            $this->audit->audit('device_session.signed_out_others', $user, after: ['devices_signed_out_count' => count($revoked)]);

            return $revoked;
        }, 2);
    }
}
