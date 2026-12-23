<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Support\SiteFixtures;

/*
 * plan-WP-10 decisions 10 and 41: page views, doctor searches and pictures each have a bucket of their own, all counted
 * by the visitor's address; and a visitor over a limit reads a page, not JSON. The emergency line is drawn in the
 * browser by the page `website/error` from the status, so here the page and its status are asserted; the line itself
 * is in the page's own test.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    SiteFixtures::content();
});

/** Opens an address $times times and gives the last answer. */
function siteOpen(object $test, string $address, int $times): TestResponse
{
    $answer = null;
    for ($i = 0; $i < $times; $i++) {
        $answer = $test->get($address);
    }
    assert($answer instanceof TestResponse);

    return $answer;
}

it('refuses the fourth search when three are allowed, and still opens the plain and the filtered list', function (): void {
    SiteFixtures::setting('rate_limits.site_search', [3, 1]);

    siteOpen($this, '/bn/doctors?q=heart', 3)->assertOk();
    $this->get('/bn/doctors?q=heart')->assertStatus(429);
    $this->get('/bn/doctors?q=another')->assertStatus(429);

    $this->get('/bn/doctors')->assertOk();
    $this->get('/bn/doctors?filter%5Bsex%5D=female')->assertOk();
    $this->get('/bn/doctors?q=%20')->assertOk();
    $this->get('/bn')->assertOk();
});

it('does not count a list opened without search text as a search', function (): void {
    SiteFixtures::setting('rate_limits.site_search', [1, 1]);

    siteOpen($this, '/bn/doctors', 5)->assertOk();

    $this->get('/bn/doctors?q=heart')->assertOk();
});

it('counts a search as a page view too', function (): void {
    SiteFixtures::setting('rate_limits.site', [2, 1]);

    siteOpen($this, '/bn/doctors?q=heart', 2)->assertOk();

    $this->get('/bn')->assertStatus(429);
});

it('allows 300 page views a minute and refuses the next, over all website addresses together', function (): void {
    siteOpen($this, '/robots.txt', 298)->assertOk();
    $this->get('/')->assertStatus(302);
    $this->get('/bn')->assertOk();

    $this->get('/en')->assertStatus(429);

    $this->clock->advance('61 seconds');
    $this->get('/en')->assertOk();
});

it('shows a page over the limit: its language, its status, how long to wait', function (string $address, string $language): void {
    SiteFixtures::setting('rate_limits.site', [1, 1]);
    $this->get($address);

    $answer = $this->get($address)->assertStatus(429);
    $page = SiteFixtures::page($answer);

    expect((string) $answer->headers->get('Content-Type'))->toStartWith('text/html')
        ->and($page['component'])->toBe('website/error')
        ->and($page['props']['status'])->toBe(429)
        ->and($page['props']['prefs']['locale'])->toBe($language)
        ->and(array_keys($page['props']))->toEqualCanonicalizing(['status', 'site', 'seo', 'errors', 'brand', 'prefs', 'auth', 'sampleMode'])
        ->and((int) $answer->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and($answer->headers->get('X-RateLimit-Limit'))->toBe('1')
        ->and($answer->headers->get('X-RateLimit-Remaining'))->toBe('0')
        ->and($answer->headers->has('ETag'))->toBeFalse()
        ->and($answer->headers->getCookies())->toBe([])
        ->and($answer->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
})->with([['/bn', 'bn'], ['/en/about', 'en'], ['/en/no-such-page', 'en'], ['/no-such-page', 'bn']]);

it('shows the same page to an in-page visit, so no error box opens', function (): void {
    SiteFixtures::setting('rate_limits.site_search', [1, 1]);
    $this->withHeaders(SiteFixtures::visit());
    $this->get('/en/doctors?q=heart')->assertOk();

    $answer = $this->get('/en/doctors?q=heart')->assertStatus(429)->assertHeader('X-Inertia', 'true');

    expect($answer->json('component'))->toBe('website/error')
        ->and($answer->json('props.status'))->toBe(429)
        ->and($answer->json('props.prefs.locale'))->toBe('en')
        ->and((int) $answer->headers->get('Retry-After'))->toBeGreaterThan(0);
});

it('keeps the problem answer for a call that asks for JSON', function (string $address): void {
    SiteFixtures::setting('rate_limits.site', [1, 1]);
    $this->getJson($address);

    $answer = $this->getJson($address)->assertStatus(429)->assertHeader('Content-Type', 'application/problem+json');

    expect($answer->json('code'))->toBe('too_many_attempts')
        ->and((int) $answer->headers->get('Retry-After'))->toBeGreaterThan(0);
})->with(['/bn', '/robots.txt', '/']);

it('answers plain words where there is no page to show', function (string $address, string $cookie, string $words): void {
    SiteFixtures::setting('rate_limits.site', [1, 1]);
    $this->withUnencryptedCookie('locale', $cookie);
    $this->get($address);

    $answer = $this->get($address)->assertStatus(429);

    expect((string) $answer->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and((string) $answer->getContent())->toContain($words)->not->toContain('<')->not->toContain('{')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and((int) $answer->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and($answer->headers->get('X-RateLimit-Limit'))->toBe('1')
        ->and($answer->headers->getCookies())->toBe([]);
})->with(['/robots.txt', '/sitemap.xml', '/'])->with([
    'English' => ['en', '1 minute'],
    'Bangla' => ['bn', 'মিনিট'],
]);

it('keeps the plain status for a part of a page asked for again', function (): void {
    SiteFixtures::setting('rate_limits.site', [1, 1]);
    $this->get('/bn');

    $answer = $this->withHeaders([...SiteFixtures::visit(), 'X-Inertia-Partial-Component' => 'website/home', 'X-Inertia-Partial-Data' => 'brand'])->get('/bn');

    expect($answer->getStatusCode())->toBe(429)->and($answer->headers->has('X-Inertia'))->toBeFalse();
});

it('counts the same with and without a signed-in caller', function (): void {
    SiteFixtures::setting('rate_limits.site', [2, 1]);

    $this->get('/bn')->assertOk();
    $this->actingAs(User::factory()->create());
    $this->get('/bn')->assertOk();
    $this->get('/bn')->assertStatus(429);
});

it('counts the visitor behind a trusted proxy, not the proxy', function (): void {
    SiteFixtures::setting('rate_limits.site', [1, 1]);
    config(['trustedproxy.proxies' => ['127.0.0.1']]);
    $from = fn (string $ip): TestResponse => $this->withHeaders(['X-Forwarded-For' => $ip])->get('/bn');

    $from('203.0.113.7')->assertOk();
    $from('198.51.100.9')->assertOk();
    $from('203.0.113.7')->assertStatus(429);
});

it('gives nobody a fresh count for a made-up X-Forwarded-For', function (): void {
    SiteFixtures::setting('rate_limits.site', [1, 1]);
    config(['trustedproxy.proxies' => []]);

    $this->withHeaders(['X-Forwarded-For' => '203.0.113.7'])->get('/bn')->assertOk();
    $this->withHeaders(['X-Forwarded-For' => '198.51.100.9'])->get('/bn')->assertStatus(429);
});

it('keeps pictures and pages apart, both ways', function (): void {
    SiteFixtures::setting('rate_limits.site', [2, 1]);
    SiteFixtures::setting('rate_limits.media', [3, 1]);
    $id = '0193b6f2-7c1a-7000-8000-000000000001';

    $this->get("/media/{$id}")->assertNotFound();
    $this->get("/media/{$id}/480")->assertNotFound();
    $this->get("/brand/logo/{$id}")->assertNotFound();
    $this->get("/media/{$id}/480")->assertStatus(429);

    siteOpen($this, '/bn', 2)->assertOk();
    $this->get('/bn')->assertStatus(429);
});
