<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * "Sign out this device" in the device list (plan-WP-07 decision 22, R2, R4): the person's own row only (another
 * user's id, or one already revoked, is 404 like a missing one). In one transaction: `revoked_at`, trust dropped,
 * the device's API tokens deleted and its push and VoIP tokens cleared (DeviceSessionRevoker), the `device_revoked`
 * event and the audit row. That browser's session ends at its next request (EnsureDeviceSessionActive); that app's
 * token gets 401 at once.
 */
final class RevokeDeviceSession
{
    public function __construct(
        private readonly DeviceSessionRevoker $revoker,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ModelNotFoundException not the person's live device session */
    public function handle(User $user, string $deviceSessionId): void
    {
        DB::transaction(function () use ($user, $deviceSessionId): void {
            if (! $this->revoker->revokeOne($user->id, $deviceSessionId, $user->id)) {
                throw (new ModelNotFoundException)->setModel(DeviceSession::class, [$deviceSessionId]);
            }
            $this->audit->audit('device_session.revoked', DeviceSession::query()->findOrFail($deviceSessionId),
                after: ['revoked_by' => $user->id]);
        }, 2);
    }
}
