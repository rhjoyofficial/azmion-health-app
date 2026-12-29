<?php

declare(strict_types=1);

use Tests\Support\SiteFixtures;

/*
 * NFR-03: a page of the website loads the stylesheet of the website and never that of the other areas (css/site.css; what
 * is in it: resources/js/site/site-styles.test.ts). Its head names the whole one for a visit that goes on into another area
 * without a new document (resources/js/lib/area-styles.ts).
 */

/** @return array{styles: list<string>, named: list<string>} the stylesheets a page loads, and the one it only names */
function siteStylesOf(string $address, int $status = 200): array
{
    $html = (string) test()->get($address)->assertStatus($status)->getContent();
    preg_match_all('#<link rel="stylesheet"[^>]*href="([^"]+)"#', $html, $styles);
    preg_match_all('#<meta name="app-styles" content="([^"]+)">#', $html, $named);

    return ['styles' => $styles[1], 'named' => $named[1]];
}

beforeEach(function (): void {
    SiteFixtures::boot();
    SiteFixtures::content();
});

it('loads the styles of the website alone on every page of it', function (): void {
    foreach ([...array_column(SiteFixtures::PAGES, 0), '/en', '/en/doctors'] as $address) {
        expect(siteStylesOf($address))->toBe(['styles' => ['/build/assets/site-a.css'], 'named' => ['/build/assets/app-a.css']], $address);
    }
    expect(siteStylesOf('/bn/no-such-page', 404)['styles'])->toBe(['/build/assets/site-a.css']);
});

it('loads the whole stylesheet on a page of another area', function (): void {
    // The build of these tests names the pages of the website; one more page, as Vite writes it. A build of its own, because
    // Vite keeps the list of the first one.
    SiteFixtures::build('styles');
    $path = public_path('build/manifest.json');
    $page = 'resources/js/pages/patient/auth/sign-in.tsx';
    $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    file_put_contents($path, json_encode([...$manifest, $page => ['file' => 'assets/patient-sign-in.js', 'src' => $page, 'isEntry' => true]], JSON_THROW_ON_ERROR));

    expect(siteStylesOf('/app/sign-in'))->toBe(['styles' => ['/build/assets/app-styles.css'], 'named' => []]);
});
