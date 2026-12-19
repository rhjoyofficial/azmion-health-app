<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\UserTwoFactor;
use Carbon\CarbonInterface;

/**
 * What the security pages and `/me/two-factor`, `/me/devices` show about the person's own account (FR-ACC-13, CR-05,
 * C-17): the two-step state and the device list. Own rows only; no token, hash or full IP ever leaves.
 */
final class SecurityOverview
{
    public function __construct(private readonly TwoStepRoles $roles) {}

    /** @return array{enabled: bool, method: string, mayDisable: bool, totpAvailable: bool, totpRecommended: bool, recoveryCodesLeft: int|null} */
    public function twoStep(User $user): array
    {
        $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->first();
        $method = $twoFactor?->method === 'totp' ? 'totp' : 'pin';
        $codes = $this->roles->activeCodes($user->id);

        return [
            'enabled' => $twoFactor === null || $twoFactor->enabled,
            'method' => $method,
            'mayDisable' => $this->roles->mayDisable($codes),
            'totpAvailable' => in_array($user->account_kind, ['staff', 'doctor'], true),
            'totpRecommended' => array_intersect($codes, ['ADM', 'FIN']) !== [],
            'recoveryCodesLeft' => $method === 'totp' ? RecoveryCodes::remaining($twoFactor->recovery_codes_enc) : null,
        ];
    }

    /**
     * Non-revoked device sessions, newest use first (R4: signed in or signed out but still trusted).
     *
     * @return list<array{id: string, name: string, app: string, platform: string, isThisDevice: bool, state: string, lastSeenAt: string, signedInAt: string, ipMasked: string|null}>
     */
    public function devices(User $user, ?string $currentId, int $limit = 50, int $offset = 0): array
    {
        return array_values(DeviceSession::query()->where('user_id', $user->id)->whereNull('revoked_at')
            ->orderByDesc('last_seen_at')->orderByDesc('id')->offset($offset)->limit($limit)->get()
            ->map(fn (DeviceSession $row): array => [
                'id' => (string) $row->getKey(),
                'name' => (string) ($row->getAttribute('device_name') ?? ''),
                'app' => (string) $row->getAttribute('app'),
                'platform' => (string) $row->getAttribute('platform'),
                'isThisDevice' => $row->getKey() === $currentId,
                'state' => $row->getAttribute('ended_at') === null ? 'signed_in' : 'signed_out',
                'lastSeenAt' => self::iso($row->getAttribute('last_seen_at')),
                'signedInAt' => self::iso($row->getAttribute('created_at')),
                'ipMasked' => self::maskIp($row->getAttribute('ip_last')),
            ])->all());
    }

    public static function maskIp(mixed $ip): ?string
    {
        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        if (str_contains($ip, ':')) {
            $parts = explode(':', $ip);

            return implode(':', array_slice($parts, 0, 3)).':x';
        }
        $parts = explode('.', $ip);

        return "{$parts[0]}.{$parts[1]}.{$parts[2]}.x";
    }

    private static function iso(mixed $at): string
    {
        return $at instanceof CarbonInterface ? $at->utc()->toIso8601ZuluString() : '';
    }
}
