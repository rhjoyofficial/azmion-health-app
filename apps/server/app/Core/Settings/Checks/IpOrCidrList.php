<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/** spec/08 2.3 `payments.sslcommerz_ipn_ips`: each item an IPv4 address or an IPv4 CIDR block (prefix 0 to 32). */
final class IpOrCidrList implements CrossSettingCheck
{
    public function keys(): array
    {
        return ['payments.sslcommerz_ipn_ips'];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        foreach (is_array($value) ? $value : [] as $item) {
            if (! is_string($item) || ! self::isIpv4OrCidr($item)) {
                return 'may hold only IPv4 addresses or CIDR blocks, not '.(is_string($item) ? $item : gettype($item));
            }
        }

        return null;
    }

    public static function isIpv4OrCidr(string $item): bool
    {
        $parts = explode('/', $item);
        if (count($parts) > 2 || filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        return count($parts) === 1 || (preg_match('/\A(?:\d|[12]\d|3[0-2])\z/', $parts[1]) === 1);
    }
}
