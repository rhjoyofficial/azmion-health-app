<?php

declare(strict_types=1);

use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesSeo;

/*
 * plan-WP-10 decisions 7, 12 and 13: /robots.txt closes the whole website until it is open to search engines; then it opens
 * the pages and the pictures, keeps the signed-in surfaces closed and names the sitemap.
 */

beforeEach(function (): void {
    SiteFixtures::boot();
});

it('closes everything and names no sitemap while the website is closed', function (bool $sampleMode, bool $indexing): void {
    SiteFixturesSeo::cell($sampleMode, $indexing);

    $answer = $this->get('/robots.txt')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    expect((string) $answer->getContent())->toBe("User-agent: *\nDisallow: /\n")
        ->and((string) $answer->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($answer->headers->get('Cache-Control'))->toBe('max-age=300, public');
})->with(SiteFixturesSeo::closedCells());

it('opens the pages and the pictures, and nothing of the signed-in surfaces', function (): void {
    SiteFixturesSeo::open();
    $answer = $this->get('/robots.txt')->assertOk();
    $robots = (string) $answer->getContent();

    $open = [
        ...array_map(fn (array $page): string => $page[0], array_values(SiteFixtures::PAGES)),
        '/', '/en', '/sitemap.xml', '/media/'.SiteFixtures::DOCTOR.'/960', '/brand/og-default.png', '/build/assets/app.css',
    ];
    $closed = ['/app', '/app/sign-in', '/console', '/console/queue', '/admin', '/admin/settings', '/api/v1/config', '/dev', '/dev/kit'];

    expect(array_filter($open, fn (string $path): bool => ! SiteFixturesSeo::mayFetch($robots, $path)))->toBe([])
        ->and(array_filter($closed, fn (string $path): bool => SiteFixturesSeo::mayFetch($robots, $path)))->toBe([])
        ->and($robots)->toStartWith("User-agent: *\n")
        ->and(substr_count($robots, 'User-agent'))->toBe(1)
        ->and($answer->headers->has('X-Robots-Tag'))->toBeFalse()
        ->and((string) $answer->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($answer->headers->getCookies())->toBe([]);
});

it('names the sitemap with the address of APP_URL, never of the request', function (): void {
    SiteFixturesSeo::open();
    config(['trustedproxy.proxies' => ['127.0.0.1']]);

    $answer = $this->withHeaders(['X-Forwarded-Host' => 'evil.example', 'Referer' => 'https://evil.example/x'])->get('http://evil.example/robots.txt?u=evil.example')->assertOk();

    expect(explode("\n", (string) $answer->getContent()))->toContain('Sitemap: '.SiteFixtures::PUBLIC_URL.'/sitemap.xml')
        ->and($answer->headers."\n".$answer->getContent())->not->toContain('evil.example');
});

it('may be kept for as long as the setting says, open or closed', function (int $seconds): void {
    SiteFixtures::setting('site.feeds_max_age_seconds', $seconds);
    $closed = $this->get('/robots.txt')->headers->get('Cache-Control');
    SiteFixturesSeo::open();

    expect([$closed, $this->get('/robots.txt')->headers->get('Cache-Control')])->toBe(["max-age={$seconds}, public", "max-age={$seconds}, public"]);
})->with([0, 86400]);
