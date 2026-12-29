<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Tests\Support\SiteFixtures;

/*
 * When the script files do not arrive, a page would stay white. Beside the empty app stands a short block from the server that
 * says so, in every area; the style sheets show it late and only while the app is empty (resources/js/not-loaded.browser.test.tsx,
 * and the journey in tests/site/page-journeys.mjs).
 */

/** The block as the page sends it, without the space between its tags; '' when there is none behind the app. */
function notLoadedBlock(string $address): string
{
    $html = (string) test()->get($address)->getContent();
    preg_match('#<div id="app"[^>]*></div>.*?(<div id="not-loaded".*?</div>)\s*</body>#s', $html, $found);

    return trim((string) preg_replace('#\s*(<[^>]+>)\s*#', '$1', $found[1] ?? ''));
}

beforeEach(function (): void {
    SiteFixtures::boot();
    SiteFixtures::content();
});

it('says in the language of the page what happened, loads the same address again and names 999', function (string $address, array $words): void {
    [$message, $again, $emergency] = $words;
    $block = notLoadedBlock($address);

    expect($block)->toContain("<p>{$message}</p>")
        ->and($block)->toMatch('#<a href=""[^>]*>'.preg_quote($again, '#').'</a>#')
        ->and($block)->toMatch('#<a href="tel:999"[^>]*>'.preg_quote($emergency, '#').'</a>#')
        ->and(substr_count($block, '<a '))->toBe(2);
})->with([
    'Bangla' => ['/bn', ['এটি লোড করা যায়নি। সংযোগ দেখে আবার চেষ্টা করুন।', 'পাতাটি আবার লোড করুন', 'জরুরি? 999 নম্বরে কল করুন']],
    'English' => ['/en/faq', ['We could not load this. Check your connection and try again.', 'Reload the page', 'Emergency? Call 999']],
]);

it('stands on a page of every area, with no style and no script in it', function (): void {
    $components = ['error', 'patient/auth/sign-in', 'console/auth/sign-in', 'admin/auth/sign-in'];
    // The build of these tests names the pages of the website only.
    SiteFixtures::build('not-loaded');
    $path = public_path('build/manifest.json');
    $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    foreach ($components as $component) {
        $page = "resources/js/pages/{$component}.tsx";
        $manifest[$page] = ['file' => 'assets/other.js', 'src' => $page, 'isEntry' => true];
        Route::middleware('web')->get("/_not-loaded-test/{$component}", fn () => Inertia::render($component, ['status' => 404]));
    }
    file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));

    foreach ($components as $component) {
        expect(notLoadedBlock("/_not-loaded-test/{$component}"))
            ->toContain('tel:999')->not->toContain('style=')->not->toContain('<script')->not->toContain('<style');
    }
});

it('says nothing of what a visitor typed, so the page keeps one tag', function (): void {
    expect(notLoadedBlock('/bn/faq?utm_source=typed-words'))->toBe(notLoadedBlock('/bn/faq'))->not->toBe('');
});

it('is no text for the result of a search engine', function (): void {
    expect(notLoadedBlock('/bn'))->toContain(' data-nosnippet');
});
