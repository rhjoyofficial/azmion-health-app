<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

/**
 * Only the network of an address goes into a security log (spec/03 8.6): IPv4 /24, IPv6 /48, host bits zero, as the
 * `auth_events.ip` CHECK wants. Anything that is not an address gives null.
 */
final class IpPrefix
{
    public static function of(?string $ip): ?string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($ip);
        if ($packed === false) {
            return null;
        }

        $keep = strlen($packed) === 4 ? 3 : 6;
        $network = inet_ntop(substr($packed, 0, $keep).str_repeat("\0", strlen($packed) - $keep));

        return $network === false ? null : $network.'/'.($keep * 8);
    }
}
