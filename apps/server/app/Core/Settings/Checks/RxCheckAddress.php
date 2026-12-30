<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * plan-WP-17 decision 31, `rx.check_address`: what stands in the QR of every new prescription and in letters beside it. Empty means the
 * address of our website. Only https, a name without a path, and only a name this server answers to, so a typing error cannot send
 * every pharmacy to a stranger.
 */
final class RxCheckAddress implements CrossSettingCheck
{
    private const string KEY = 'rx.check_address';

    public function keys(): array
    {
        return [self::KEY];
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if ($value === '') {
            return null;
        }
        if (! is_string($value) || preg_match('~\Ahttps://([a-z0-9]+(?:[.-][a-z0-9]+)*\.[a-z]{2,})\z~', $value, $found) !== 1) {
            return 'must look like https://check.example.com, in small letters, without anything after the name';
        }

        return in_array($found[1], self::ownNames(), true) ? null : 'this server does not answer to that name; add it to the server first';
    }

    /** @return list<string> */
    private static function ownNames(): array
    {
        $listed = config('app.trusted_hosts');

        return [
            ...(is_array($listed) ? array_values(array_filter($listed, is_string(...))) : []),
            (string) parse_url((string) config('app.url'), PHP_URL_HOST),
        ];
    }
}
