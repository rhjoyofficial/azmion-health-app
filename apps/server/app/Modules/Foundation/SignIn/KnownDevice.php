<?php

declare(strict_types=1);

namespace App\Modules\Foundation\SignIn;

use App\Core\Database\Casts\Bytea;
use App\Modules\Foundation\Models\DeviceSession;
use Illuminate\Database\Eloquent\Builder;

/**
 * Was this device signed in with the login of this number before (plan-WP-15 decision 6)? The proof is the trust token of
 * plan-WP-07 decision 21, by the same rule as StartDeviceSession::knownRow(): a live trusted row of this login and app. A device
 * that was signed out keeps its trust, because that is where the next code is asked for; one that was removed from the list does
 * not. Never `X-Device-Id`, which anybody can invent.
 */
final class KnownDevice
{
    /** The id of the login it proves, or null. Asks the database only when a token was sent, whatever the number. */
    public static function of(DeviceInfo $device, Surface $surface, string $phoneHash): ?string
    {
        foreach ($surface->accountKinds() as $kind) {
            $hash = $device->trustTokenHash($kind);
            if ($hash === null) {
                continue;
            }
            $userId = DeviceSession::query()
                ->where('trust_token_hash', Bytea::literal($hash))
                ->where('app', $device->app)
                ->whereNull('revoked_at')
                ->whereNotNull('trusted_at')
                ->whereHas('user', fn (Builder $user) => $user->where('phone_hash', Bytea::literal($phoneHash))->where('account_kind', $kind))
                ->value('user_id');
            if (is_string($userId)) {
                return $userId;
            }
        }

        return null;
    }
}
