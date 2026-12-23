<?php

declare(strict_types=1);

namespace App\Modules\Web\Settings;

use App\Core\Content\SafeHref;
use App\Core\Settings\CrossSettingCheck;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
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

    /** Setting => the store, the pattern of the whole address, the short form an admin is shown. */
    private const array STORES = [
        'apps.android_store_url' => ['Google Play', '~\Ahttps://play\.google\.com/store/apps/details\?id=[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)+\z~', 'https://play.google.com/store/apps/details?id=...'],
        // The name part may hold an escaped Bangla name (bytes from %80 up), never an escaped slash or control character.
        'apps.ios_store_url' => ['App Store', '~\Ahttps://apps\.apple\.com/(?:[a-z]{2}/)?app/(?:(?:[A-Za-z0-9-]|%[89A-Fa-f][0-9A-Fa-f])+/)?id[0-9]{5,15}\z~', 'https://apps.apple.com/app/id...'],
    ];

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(self::STORES);
    }

    public function problem(string $key, mixed $value, SettingScope $scope, CarbonImmutable $effectiveFrom, SettingsService $settings): ?string
    {
        if (self::accepts($key, $value)) {
            return null;
        }

        // The admin reads this text. It shows the short form, because the link a store page offers to copy often carries more
        // after the app id (lead decision G12), and it does not repeat what was typed.
        return Words::get('admin_settings.error.store_address', ['store' => self::STORES[$key][0], 'example' => self::STORES[$key][2]]);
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
