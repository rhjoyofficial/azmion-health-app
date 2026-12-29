<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Web\Settings\StoreAddress;
use App\Modules\Web\WebServiceProvider;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Tests\Support\FactorsFixtures;

/*
 * plan-WP-10 decision 36 (review R2-01): the two store addresses are links of the home page, so a value that a browser
 * would open anywhere else must never be saved, and the page asks the same rule again before it prints one. The rule
 * reads the whole string; it never parses an address and compares hosts, because PHP and a browser parse differently.
 */

const STORE_ANDROID = 'apps.android_store_url';

const STORE_IOS = 'apps.ios_store_url';

const STORE_ANDROID_GOOD = 'https://play.google.com/store/apps/details?id=com.azmion.dorodi_app';

const STORE_IOS_GOOD = 'https://apps.apple.com/bd/app/dorodi-health/id1234567890';

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    $this->actingAs(User::factory()->create());
    FactorsFixtures::allowSettings();
    $this->settings = app(SettingsService::class);
});

dataset('hostile store addresses', [
    'a backslash before the real host' => [STORE_ANDROID, 'https://evil.example\@play.google.com/store/apps/details?id=a.b'],
    'the store as a user name' => [STORE_ANDROID, 'https://play.google.com@evil.example/'],
    'a look-alike host' => [STORE_ANDROID, 'https://play.google.com.evil.example/store/apps/details?id=a.b'],
    'a port' => [STORE_ANDROID, 'https://play.google.com:8443/store/apps/details?id=a.b'],
    'http' => [STORE_ANDROID, 'http://play.google.com/store/apps/details?id=a.b'],
    'no scheme' => [STORE_ANDROID, '//play.google.com/store/apps/details?id=a.b'],
    'a script' => [STORE_ANDROID, 'javascript:alert(1)'],
    'a trailing dot after the host' => [STORE_ANDROID, 'https://play.google.com./store/apps/details?id=a.b'],
    'an upper-case host' => [STORE_ANDROID, 'https://PLAY.google.com/store/apps/details?id=a.b'],
    'an encoded slash in the host place' => [STORE_ANDROID, 'https://play.google.com%2Fstore/apps/details?id=a.b'],
    'an encoded slash in the name part' => [STORE_IOS, 'https://apps.apple.com/app/x%2F..%2Fevil/id1234567890'],
    'an encoded backslash in the name part' => [STORE_IOS, 'https://apps.apple.com/app/x%5Cevil/id1234567890'],
    'a newline inside' => [STORE_ANDROID, "https://play.google.com/store/apps/details?id=a\n.b"],
    'a newline at the end' => [STORE_ANDROID, STORE_ANDROID_GOOD."\n"],
    'a newline at the end of the iPhone link' => [STORE_IOS, STORE_IOS_GOOD."\n"],
    'a tab' => [STORE_ANDROID, "https://play.google.com/\tstore/apps/details?id=a.b"],
    'a space at the end' => [STORE_ANDROID, STORE_ANDROID_GOOD.' '],
    'a fragment' => [STORE_ANDROID, STORE_ANDROID_GOOD.'#x'],
    // Real links that people copy; the site wants the short form (lead decision G12, 23 Dec 2026).
    'the language of the store after the app id' => [STORE_ANDROID, STORE_ANDROID_GOOD.'&hl=en_US'],
    'the mark of the share button after the app id' => [STORE_ANDROID, STORE_ANDROID_GOOD.'&pcampaignid=web_share'],
    'the mark of the Apple lookup after the app id' => [STORE_IOS, STORE_IOS_GOOD.'?uo=4'],
    'a slash after the Android app id' => [STORE_ANDROID, STORE_ANDROID_GOOD.'/'],
    'a slash after the iPhone app id' => [STORE_IOS, STORE_IOS_GOOD.'/'],
    'a second parameter' => [STORE_ANDROID, STORE_ANDROID_GOOD.'&url=https://evil.example'],
    '301 characters' => [STORE_ANDROID, str_pad(STORE_ANDROID_GOOD, 301, 'a')],
    'the Android link in the iPhone setting' => [STORE_IOS, STORE_ANDROID_GOOD],
    'the iPhone link in the Android setting' => [STORE_ANDROID, STORE_IOS_GOOD],
    'an app id without a dot' => [STORE_ANDROID, 'https://play.google.com/store/apps/details?id=dorodi'],
    'another page of the store' => [STORE_IOS, 'https://apps.apple.com/bd/developer/evil/id1234567890'],
]);

it('refuses every hostile store address when it is saved, and keeps the old value', function (string $key, string $address): void {
    expect(fn () => $this->settings->set($key, $address, SettingScope::global(), 'test'))->toThrow(InvalidSettingValue::class);

    expect($this->settings->fresh($key))->toBe('');
})->with('hostile store addresses');

it('refuses them itself, not by luck of the text type: no link comes out for the page either', function (string $key, string $address): void {
    expect(StoreAddress::accepts($key, $address))->toBeFalse()
        ->and(StoreAddress::link($key, $address))->toBeNull();
})->with('hostile store addresses');

it('saves one good link of each kind and the empty value, and gives the page the link', function (string $key, string $address, ?string $link): void {
    $this->settings->set($key, $address, SettingScope::global(), 'test');

    expect($this->settings->fresh($key))->toBe($address)
        ->and(StoreAddress::link($key, $address))->toBe($link);
})->with([
    'Android' => [STORE_ANDROID, STORE_ANDROID_GOOD, STORE_ANDROID_GOOD],
    'Android with an upper-case letter in the app id' => [STORE_ANDROID, 'https://play.google.com/store/apps/details?id=com.bKash.customerapp', 'https://play.google.com/store/apps/details?id=com.bKash.customerapp'],
    'iPhone' => [STORE_IOS, STORE_IOS_GOOD, STORE_IOS_GOOD],
    'iPhone without a country and a name' => [STORE_IOS, 'https://apps.apple.com/app/id1234567890', 'https://apps.apple.com/app/id1234567890'],
    'iPhone with an escaped Bangla name' => [STORE_IOS, 'https://apps.apple.com/bd/app/%E0%A6%A6%E0%A6%B0%E0%A6%A6%E0%A7%80/id1234567890', 'https://apps.apple.com/bd/app/%E0%A6%A6%E0%A6%B0%E0%A6%A6%E0%A7%80/id1234567890'],
    'empty' => [STORE_ANDROID, '', null],
]);

it('gives no link for a value that is no text or for another setting', function (string $key, mixed $value): void {
    expect(StoreAddress::accepts($key, $value))->toBeFalse()->and(StoreAddress::link($key, $value))->toBeNull();
})->with([
    'null' => [STORE_ANDROID, null],
    'a list' => [STORE_ANDROID, [STORE_ANDROID_GOOD]],
    'another key' => ['brand.name_en', STORE_ANDROID_GOOD],
]);

it('names the two settings and says in the language of the admin what to type: the short form, nothing after the app id', function (string $locale, string $nothing): void {
    app()->setLocale($locale);
    $check = new StoreAddress;
    $problem = fn (string $key, string $value): ?string => $check->problem($key, $value, SettingScope::global(), app(Clock::class)->now(), $this->settings);

    expect($check->keys())->toBe([STORE_ANDROID, STORE_IOS])
        ->and($problem(STORE_ANDROID, 'https://evil.example/'))->toContain($nothing, 'https://play.google.com/store/apps/details?id=...')->not->toContain('evil.example')
        ->and($problem(STORE_IOS, STORE_IOS_GOOD.'?uo=4'))->toContain($nothing, 'https://apps.apple.com/app/id...')->not->toContain('uo=4')
        ->and($problem(STORE_IOS, ''))->toBeNull();

    // The help text under the field says the same before anything is typed.
    foreach ([STORE_ANDROID => 'https://play.google.com/store/apps/details?id=...', STORE_IOS => 'https://apps.apple.com/app/id...'] as $key => $example) {
        expect(__("settings_catalogue.{$key}.description"))->toContain($nothing, $example);
    }
})->with([
    'English' => ['en', 'nothing after the app id'],
    'Bangla' => ['bn', 'অ্যাপ আইডির পরে কিছু নয়'],
]);

it('is registered with a cached route file too', function (): void {
    $running = Container::getInstance();

    try {
        $cached = new Application(base_path());
        $cached->instance('routes.cached', true);
        $provider = new WebServiceProvider($cached);
        $provider->register();
        $provider->boot();
        $checks = array_map(fn (object $check): string => $check::class, iterator_to_array($cached->tagged(SettingsService::CROSS_CHECKS)));
    } finally {
        Container::setInstance($running);
    }

    expect($checks)->toBe([StoreAddress::class]);
});
