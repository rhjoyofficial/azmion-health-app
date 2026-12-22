<?php

declare(strict_types=1);

use App\Core\Http\RateLimits;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;

/*
 * plan-WP-10 decision 10: what the limiters `site` and `site_search` count, read from RateLimits itself. How a refused
 * visitor is answered, over real routes, is SiteRateLimitTest.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
});

/** @return list<array{string, int, int}> [key, count, seconds] of each limit that would count this request */
function siteLimitsOf(string $limiter, string $address, string $ip = '203.0.113.7', ?Closure $user = null): array
{
    $request = Request::create($address, 'GET', server: ['REMOTE_ADDR' => $ip]);
    $request->setUserResolver($user ?? fn () => null);

    return array_map(fn (Limit $limit): array => [$limit->key, $limit->maxAttempts, $limit->decaySeconds], RateLimits::limitsFor($limiter, $request));
}

it('has both settings with the numbers of the plan: 300 pages and 60 searches a minute', function (string $key, array $default): void {
    expect(app(SettingsService::class)->get($key))->toBe($default);
})->with([
    'pages' => ['rate_limits.site', [300, 1]],
    'searches' => ['rate_limits.site_search', [60, 1]],
]);

it('names both settings in both languages, in words a person can read', function (string $key): void {
    foreach (['bn', 'en'] as $locale) {
        /** @var array<string, string> $words */
        $words = json_decode((string) file_get_contents(lang_path("json/settings_catalogue/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);

        expect($words["settings_catalogue.{$key}.label"] ?? '')->not->toBe('')
            ->and($words["settings_catalogue.{$key}.description"] ?? '')->not->toBe('');
    }
})->with(['rate_limits.site', 'rate_limits.site_search']);

it('counts by address only and never asks for the user, who would wake the session guard and its cookie', function (string $limiter): void {
    $asked = 0;
    $user = User::factory()->create();
    $resolver = function () use (&$asked, $user): User {
        $asked++;

        return $user;
    };

    expect(siteLimitsOf($limiter, '/bn/doctors?q=heart', user: $resolver))->toBe(siteLimitsOf($limiter, '/bn/doctors?q=heart'))
        ->and(siteLimitsOf($limiter, '/bn/doctors?q=heart'))->not->toBe(siteLimitsOf($limiter, '/bn/doctors?q=heart', '198.51.100.9'))
        ->and(siteLimitsOf($limiter, '/bn/doctors?q=heart'))->toHaveCount(1)
        ->and($asked)->toBe(0);
})->with(['site', 'site_search']);

it('counts a request on site_search only when it carries search text, read raw', function (string $query, int $limits): void {
    expect(siteLimitsOf('site_search', '/bn/doctors'.$query))->toHaveCount($limits)
        ->and(siteLimitsOf('site', '/bn/doctors'.$query))->toHaveCount(1);
})->with([
    'no parameter' => ['', 0],
    'an empty text' => ['?q=', 0],
    'spaces only' => ['?q=%20%20', 0],
    'a filter only' => ['?filter%5Bsex%5D=female', 0],
    'a search' => ['?q=heart', 1],
    'a Bangla search' => ['?q=%E0%A6%B9%E0%A7%83%E0%A6%A6', 1],
    'the text 0' => ['?q=0', 1],
    'a search with a filter' => ['?q=heart&filter%5Bsex%5D=female', 1],
    'a search that will be refused (a list, not a text)' => ['?q%5B%5D=heart', 1],
    'a search that will be refused (far too long)' => ['?q='.str_repeat('a', 5000), 1],
]);
