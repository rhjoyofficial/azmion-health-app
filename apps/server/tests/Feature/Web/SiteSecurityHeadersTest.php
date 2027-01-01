<?php

declare(strict_types=1);

use App\Core\Http\SiteRequest;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\SiteFixtures;

/*
 * The security headers of the website pages (spec/03 8.10, repair R4-L3): no page of ours stands in a frame of another
 * site, a browser never guesses a type, and another site is not told which page of ours a visitor read. The whole policy
 * of a page is proved in Core/Http/SecurityHeadersTest; until it is strict, this much of it holds.
 */

const SITE_SECURITY_HEADERS = [
    'X-Content-Type-Options' => 'nosniff',
    'Referrer-Policy' => 'same-origin',
    'Content-Security-Policy' => "object-src 'none'; base-uri 'self'; frame-ancestors 'none'",
];

beforeEach(function (): void {
    SiteFixtures::boot();
    SiteFixtures::content();
});

/** @return array<string, string|null> */
function siteSecurityHeadersOf(TestResponse $answer): array
{
    return array_map(fn (string $name): ?string => $answer->headers->get($name), array_combine(array_keys(SITE_SECURITY_HEADERS), array_keys(SITE_SECURITY_HEADERS)));
}

it('stands on every page of the website, on the first load and on an in-page visit', function (string $address): void {
    expect(siteSecurityHeadersOf($this->get($address)->assertOk()))->toBe(SITE_SECURITY_HEADERS)
        ->and(siteSecurityHeadersOf($this->withHeaders(SiteFixtures::visit())->get($address)->assertOk()))->toBe(SITE_SECURITY_HEADERS);
})->with(array_map(fn (array $page): string => $page[0], SiteFixtures::PAGES));

it('stands on every other answer of a page too', function (Closure $ask, int $status): void {
    config(['app.debug' => false]);

    expect(siteSecurityHeadersOf($ask($this)->assertStatus($status)))->toBe(SITE_SECURITY_HEADERS);
})->with([
    'an unknown page' => [fn (object $test) => $test->get('/bn/no-such-page'), 404],
    'a path no route knows' => [fn (object $test) => $test->get('/bn/a/b/c'), 404],
    'a form nobody takes' => [fn (object $test) => $test->post('/bn/faq'), 404],
    'a page the browser still holds' => [fn (object $test) => $test->withHeaders(['If-None-Match' => (string) $test->get('/bn')->headers->get('ETag')])->get('/bn'), 304],
    'a refused search' => [fn (object $test) => $test->get('/bn/doctors?q=k'), 302],
    'over the limit' => [function (object $test) {
        SiteFixtures::setting('rate_limits.site', [1, 1]);
        $test->get('/bn');

        return $test->get('/bn');
    }, 429],
    'a failure' => [function (object $test) {
        Route::middleware(SiteRequest::PAGES)->get('{locale}/_site-test/broken', fn () => throw new RuntimeException('boom'));

        return $test->get('/en/_site-test/broken');
    }, 500],
]);
