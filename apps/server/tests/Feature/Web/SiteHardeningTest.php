<?php

declare(strict_types=1);

use App\Core\Http\RateLimits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\SiteFixtures;

/* plan-WP-10 decisions 9, 10 and 12: what the independent review of the website server found. */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    SiteFixtures::content();
    config(['app.debug' => false]);
});

it('counts one IPv6 network (/64) as one visitor, and an IPv4 address in both its forms as one', function (string $limiter): void {
    $keys = function (string $ip) use ($limiter): array {
        $request = Request::create('/bn/doctors?q=heart', 'GET', server: ['REMOTE_ADDR' => $ip]);

        return array_map(fn ($limit): string => (string) $limit->key, RateLimits::limitsFor($limiter, $request));
    };

    expect($keys('2400:c600:1:2::1'))->toBe($keys('2400:c600:1:2:ffff::9'))
        ->and($keys('2400:c600:1:2::1'))->not->toBe($keys('2400:c600:1:3::1'))
        ->and($keys('::ffff:203.0.113.7'))->toBe($keys('203.0.113.7'))
        ->and($keys('203.0.113.7'))->toBe(['ip:203.0.113.7'])->not->toBe($keys('203.0.113.8'));
})->with(['site', 'site_search', 'media', 'otp_send']);

it('counts a search whose text comes in a JSON body', function (string $address): void {
    $request = Request::create($address, 'GET', server: ['REMOTE_ADDR' => '203.0.113.7', 'CONTENT_TYPE' => 'application/json'], content: '{"q":"rahman"}');

    expect(RateLimits::limitsFor('site_search', $request))->toHaveCount(1);
})->with(['/bn/doctors', '/bn/doctors?q=']);

it('still says noindex when the settings cannot be read', function (string $address, int $status): void {
    DB::statement('ALTER TABLE setting_definitions RENAME TO setting_definitions_gone');

    $this->get($address)->assertStatus($status)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
})->with([['/bn', 500], ['/robots.txt', 500]]);

it('tells a cache that the 404 of a switched-off language differs by X-Inertia', function (): void {
    SiteFixtures::setting('lang.enabled', ['bn']);

    expect((string) $this->withHeaders(SiteFixtures::visit())->get('/en/faq')->assertNotFound()->headers->get('Vary'))->toBe('X-Inertia')
        ->and((string) $this->get('/bn/none')->assertNotFound()->headers->get('Vary'))->toBe('X-Inertia');
});

it('never sends a visitor to the Referer, also when a page validates by the framework rule', function (Closure $page): void {
    Route::middleware('site')->get('/{locale}/_site-test/refuses', $page);

    $answer = $this->withHeaders(['Referer' => 'https://evil.example/x'])->get('/bn/_site-test/refuses?page=x')->assertNotFound();

    expect($answer->headers->has('Location'))->toBeFalse()->and((string) $answer->getContent())->not->toContain('evil');
})->with([
    'validate()' => [fn (Request $request) => $request->validate(['page' => 'required|integer'])],
    'an expired page' => [fn () => abort(419)],
]);
