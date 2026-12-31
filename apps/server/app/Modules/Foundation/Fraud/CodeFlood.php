<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Fraud;

use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Actions\RaiseFraudSignal;
use App\Modules\Foundation\Support\IpPrefix;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Somebody asks for many codes for one number, or from one network, in a day: that is money for SMS, and it wakes people up. What was ASKED
 * is counted, also what a limit refused. It says nothing about the owner of the number: anybody can type it, so the line hangs on no login.
 *
 * The counts live in the cache for a day, under a hash. The list gets a line when the day's count passes the setting, and again each time
 * it passes it by as much once more: a flood of a million is a line and not a million writes.
 */
final readonly class CodeFlood
{
    public const string SIGNAL = 'otp_flood';

    private const int DAY = 86400;

    private const int SCORE = 60;

    public function __construct(private SettingsService $settings, private RaiseFraudSignal $raise) {}

    public function asked(string $phoneHash, ?string $ip): void
    {
        $this->count($this->settings->int('fraud.codes_per_day'), 'number', $phoneHash, []);
        // Our own machine is what a job or a command looks like.
        $network = $ip === null || IpUtils::checkIp($ip, ['127.0.0.0/8', '::1']) ? null : IpPrefix::of($ip);
        if ($network !== null) {
            $this->count($this->settings->int('fraud.codes_per_network_day'), 'network', hash('sha256', $network, true), ['network' => $network]);
        }
    }

    /**
     * @param  'number'|'network'  $of
     * @param  array<string, string>  $more
     */
    private function count(int $most, string $of, string $hash, array $more): void
    {
        $asked = RateLimiter::hit("fraud:codes:{$of}:".bin2hex($hash), self::DAY);
        if ($asked > $most && ($asked - 1) % $most === 0) {
            $this->raise->handle(self::SIGNAL, $of, FraudSubject::id($hash), self::SCORE, ['of' => $of, ...$more], $asked);
        }
    }
}
