<?php

declare(strict_types=1);

namespace App\Modules\Web\Settings;

use App\Core\Content\SafeHref;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;

/**
 * The store addresses of the two apps (plan-WP-10 decision 36, review R2-01): empty, or exactly one page of Google Play or of
 * the App Store. They are links on the public home page, so the rule is a whole-string match. It never parses an address
 * and compares hosts: PHP and a browser read the same crooked address differently.
 *
 * It runs when an admin saves (SettingsService::CROSS_CHECKS), and the home page asks link() again before it prints one,
 * so a value that reached the table another way shows "Coming soon" and no link.
 */
final class StoreAddress implements CrossSettingCheck
{
    private const int MAX_LENGTH = 300;

    private const string CHARACTERS = '~\A[A-Za-z0-9:/.?=_%-]+\z~';

    private const array STORES = [
        'apps.android_store_url' => ['Google Play', '~\Ahttps://play\.google\.com/store/apps/details\?id=[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)+\z~'],
        // The name part may hold an escaped Bangla name (bytes from %80 up), never an escaped slash or control character.
        'apps.ios_store_url' => ['App Store', '~\Ahttps://apps\.apple\.com/(?:[a-z]{2}/)?app/(?:(?:[A-Za-z0-9-]|%[89A-Fa-f][0-9A-Fa-f])+/)?id[0-9]{5,15}\z~'],
    ];

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(self::STORES);
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        // The value is not repeated: this text is shown to the admin.
        return self::accepts($key, $value) ? null : 'is not the address of an app in '.(self::STORES[$key][0] ?? 'a store').'; copy the link from the page of the app in the store, or leave it empty';
    }

    /** May this value be saved? Empty is allowed: the app is not in the store yet. */
    public static function accepts(string $key, mixed $value): bool
    {
        return isset(self::STORES[$key]) && ($value === '' || self::link($key, $value) !== null);
    }

    /** The address to print as a link, or null for "Coming soon": empty, or refused by the rule. */
    public static function link(string $key, mixed $value): ?string
    {
        $good = isset(self::STORES[$key]) && is_string($value)
            && strlen($value) <= self::MAX_LENGTH
            && preg_match(self::CHARACTERS, $value) === 1
            && preg_match(self::STORES[$key][1], $value) === 1
            && SafeHref::rebuild($value) === $value;

        return $good ? $value : null;
    }
}
