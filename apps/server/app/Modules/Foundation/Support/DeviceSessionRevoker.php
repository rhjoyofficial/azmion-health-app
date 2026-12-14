<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Time\Clock;
use Illuminate\Support\Facades\DB;

/**
 * Signs devices out for good (plan-WP-07 R2, R4): `revoked_at` set, trust dropped, the device's API tokens deleted
 * and its push and VoIP tokens cleared, all in the caller's transaction; one `device_revoked` event per device.
 * The web session of a revoked device ends at its next request (EnsureDeviceSessionActive, group C). Used by the
 * PIN reset and the admin reset of a second step; group C's device Actions may use it too.
 */
final class DeviceSessionRevoker
{
    public function __construct(
        private readonly Clock $clock,
        private readonly SecondStepLock $lock,
    ) {}

    /**
     * Revokes every live device session of the user except $keepId. Returns the revoked ids.
     *
     * @return list<string>
     */
    public function revokeAll(string $userId, ?string $keepId = null, ?string $revokedBy = null): array
    {
        return $this->revokeWhere($userId, null, $keepId, $revokedBy);
    }

    /** Revokes one live device session of the user (group C: "Sign out this device"); false when none matched. */
    public function revokeOne(string $userId, string $deviceSessionId, ?string $revokedBy = null): bool
    {
        return $this->revokeWhere($userId, $deviceSessionId, null, $revokedBy) !== [];
    }

    /** @return list<string> */
    private function revokeWhere(string $userId, ?string $onlyId, ?string $keepId, ?string $revokedBy): array
    {
        $now = $this->lock->time($this->clock->now());
        /** @var list<string> $ids */
        $ids = DB::table('device_sessions')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->when($onlyId !== null, fn ($query) => $query->where('id', $onlyId))
            ->when($keepId !== null, fn ($query) => $query->where('id', '<>', $keepId))
            ->lockForUpdate()
            ->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
        if ($ids === []) {
            return [];
        }

        DB::table('device_sessions')->whereIn('id', $ids)->update([
            'revoked_at' => $now,
            'revoked_by' => $revokedBy,
            'trust_token_hash' => null,
            'trusted_at' => null,
            'push_token_enc' => null,
            'voip_token_enc' => null,
            'step_up_at' => null,
            'updated_at' => $now,
        ]);
        DB::table('personal_access_tokens')->whereIn('device_session_id', $ids)->delete();
        foreach ($ids as $id) {
            $this->lock->event($userId, 'device_revoked', null, deviceSessionId: $id);
        }

        return $ids;
    }
}
