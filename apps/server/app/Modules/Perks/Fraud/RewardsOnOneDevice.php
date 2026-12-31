<?php

declare(strict_types=1);

namespace App\Modules\Perks\Fraud;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Foundation\Actions\RaiseFraudSignal;
use App\Modules\Foundation\Fraud\FraudRule;
use App\Modules\Foundation\Fraud\FraudSubject;
use App\Modules\Foundation\Fraud\MarkedDevices;
use Illuminate\Support\Facades\DB;

/**
 * The same coupon, or an invite, used by several logins on one device inside `fraud.rewards_per_device_days`. Logins are counted, family or
 * not (RT-49): a family made up for the coupons is what this looks for. An invite is paid once for a phone anyway (PayInvites); a coupon is
 * not refused, a person sees it here.
 */
final readonly class RewardsOnOneDevice implements FraudRule
{
    public const string SIGNAL = 'coupon_abuse';

    private const int SCORE = 40;

    public function __construct(private MarkedDevices $devices, private SettingsService $settings, private RaiseFraudSignal $raise, private Clock $clock) {}

    public function look(): void
    {
        $days = $this->settings->int('fraud.rewards_per_device_days');
        $since = $this->clock->now()->subDays($days)->utc()->format('Y-m-d H:i:s.uP');
        /** @var array<string, array{coupons: int, invites: int}> $found */
        $found = [];
        foreach (DB::select("SELECT encode(d.device_fingerprint_hash, 'hex') AS mark, count(DISTINCT r.user_id) AS many
              FROM coupon_redemptions r JOIN device_sessions d ON d.user_id = r.user_id AND d.device_fingerprint_hash IS NOT NULL
             WHERE r.redeemed_at > ? AND r.reversed_at IS NULL GROUP BY d.device_fingerprint_hash, r.coupon_id HAVING count(DISTINCT r.user_id) > 1", [$since]) as $row) {
            $found[$row->mark] = ['coupons' => max((int) $row->many, $found[$row->mark]['coupons'] ?? 0), 'invites' => 0];
        }
        foreach (DB::select("SELECT encode(device_fingerprint_hash, 'hex') AS mark, count(*) AS many FROM invite_redemptions
             WHERE created_at > ? AND device_fingerprint_hash IS NOT NULL GROUP BY device_fingerprint_hash HAVING count(*) > 1", [$since]) as $row) {
            $found[$row->mark] = ['coupons' => $found[$row->mark]['coupons'] ?? 0, 'invites' => (int) $row->many];
        }

        foreach ($this->devices->withoutWorkers(array_map(strval(...), array_keys($found))) as $mark) {
            $hash = (string) hex2bin($mark);
            $this->raise->handle(self::SIGNAL, 'device', FraudSubject::id($hash), self::SCORE, ['days' => $days, ...$found[$mark]], max($found[$mark]), $hash);
        }
    }
}
