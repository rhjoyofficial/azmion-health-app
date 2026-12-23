<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;

/*
 * plan-WP-10 decisions 15 and 17: one 404 for every "no", whether a route matched or not. Nobody can tell from the
 * answer that a draft, a scheduled text or a page in the other language exists.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    SiteFixtures::content();
});

/** @return array<string, list<string|null>> the headers, without the time and the count of this minute */
function siteStableHeaders(TestResponse $response): array
{
    return array_diff_key($response->headers->all(), array_flip(['date', 'x-ratelimit-remaining']));
}

it('gives a path no route knows the answer of an unknown page: status, headers and every byte of the body', function (string $path): void {
    $matched = $this->get('/bn/unknown-slug')->assertNotFound();
    $other = $this->get($path)->assertNotFound();

    expect(SiteFixtures::withoutUrl($other))->toBe(SiteFixtures::withoutUrl($matched))
        ->and(siteStableHeaders($other))->toBe(siteStableHeaders($matched));
})->with(['/bn/a/b/c', '/bn/blog/unknown', '/bn/legal/unknown', '/bn/doctors/unknown', '/bn/doctors/'.'0193b6f2-7c1a-7000-8000-00000000ffff',
    '/bn/Unknown', '/bn/'.str_repeat('a', 81), '/bn/a.php', '/unknown', '/bn/home']);

it('is the website page: its component, its own shared props, the robots header, the limiter', function (string $path): void {
    $answer = $this->get($path)->assertNotFound();
    $page = SiteFixtures::page($answer);

    expect($page['component'])->toBe('website/error')
        ->and($page['props']['status'])->toBe(404)
        ->and(array_keys($page['props']))->toEqualCanonicalizing(['status', 'site', 'seo', 'errors', 'brand', 'prefs', 'auth', 'sampleMode'])
        ->and($answer->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($answer->headers->get('X-RateLimit-Limit'))->toBe('300')
        ->and($answer->headers->getCookies())->toBe([]);
})->with(['a matched path' => '/bn/unknown-slug', 'an unmatched path' => '/bn/a/b/c', 'a path without a language' => '/unknown']);

it('gives the same 404 for a page that exists and is not live here', function (Closure $make, string $path): void {
    $make();

    $unknown = $this->get('/bn/unknown-slug');
    $answer = $this->get($path)->assertNotFound();

    expect(SiteFixtures::withoutUrl($answer))->toBe(SiteFixtures::withoutUrl($unknown));
})->with([
    'a draft' => [fn () => CmsFixtures::entry('page', 'secret', 'bn'), '/bn/secret'],
    'scheduled for tomorrow' => [function (): void {
        $entry = CmsFixtures::entry('page', 'secret', 'bn');
        CmsFixtures::schedule($entry, CmsFixtures::newest($entry), app(Clock::class)->now()->addDay()->format('Y-m-d H:i:s.uP'));
    }, '/bn/secret'],
    'live in the other language only' => [function (): void {
        $entry = CmsFixtures::entry('page', 'secret', 'en');
        CmsFixtures::publish($entry, CmsFixtures::newest($entry));
    }, '/bn/secret'],
    'a legal text asked for as a page' => [fn () => null, '/bn/privacy'],
    'a page asked for as a legal text' => [fn () => null, '/bn/legal/about'],
    'a post asked for as a page' => [fn () => null, '/bn/first-post'],
    'a page asked for as a post' => [fn () => null, '/bn/blog/about'],
    'an archived page' => [function (): void {
        DB::table('cms_entries')->where('slug', 'about')->update(['status' => 'archived']);
    }, '/bn/about'],
]);

it('knows no 403: what a visitor may not see is the common 404, byte for byte (lead decision T8)', function (Closure $refuse): void {
    config(['app.debug' => false]);
    Route::middleware('site')->get('{locale}/_site-test/forbidden', $refuse);
    $path = '/bn/_site-test/forbidden';

    $unknown = $this->get('/bn/unknown-slug')->assertNotFound();
    $page = $this->get($path)->assertNotFound();
    expect(SiteFixtures::withoutUrl($page))->toBe(SiteFixtures::withoutUrl($unknown))
        ->and(siteStableHeaders($page))->toBe(siteStableHeaders($unknown))
        ->and((string) $page->getContent())->not->toContain('Not yours');

    $json = $this->getJson($path)->assertNotFound();
    expect($json->getContent())->toBe($this->getJson('/bn/unknown-slug')->getContent());

    $visit = $this->withHeaders(SiteFixtures::visit())->get($path)->assertNotFound();
    expect(SiteFixtures::withoutUrl($visit))->toBe(SiteFixtures::withoutUrl($this->get('/bn/unknown-slug')))
        ->and($visit->json('props.status'))->toBe(404);
})->with([
    'abort' => [fn () => abort(403, 'Not yours')],
    'a policy that says no' => [fn () => throw new AuthorizationException('Not yours')],
]);

it('shows the website page for a failure too, with nothing of the failure on it', function (Closure $fail, int $status): void {
    config(['app.debug' => false]);
    Route::middleware('site')->get('{locale}/_site-test/broken', $fail);

    $answer = $this->get('/en/_site-test/broken')->assertStatus($status);
    $page = SiteFixtures::page($answer);

    expect($page['component'])->toBe('website/error')
        ->and($page['props']['status'])->toBe($status)
        ->and($page['props']['prefs']['locale'])->toBe('en')
        ->and((string) $answer->getContent())->not->toContain('boom')
        ->and($answer->headers->has('ETag'))->toBeFalse();
})->with([
    'an error' => [fn () => throw new RuntimeException('boom'), 500],
    'planned work' => [fn () => abort(503, 'boom'), 503],
]);

it('gives an in-page visit the same page as JSON', function (string $path): void {
    $answer = $this->withHeaders(SiteFixtures::visit())->get($path)->assertNotFound()->assertHeader('X-Inertia', 'true');

    expect($answer->json('component'))->toBe('website/error')->and($answer->json('props.status'))->toBe(404);
})->with(['/en/unknown-slug', '/en/a/b/c']);

it('keeps JSON for a call that asks for JSON', function (string $path): void {
    $this->getJson($path)->assertNotFound()->assertJsonStructure(['message']);
})->with(['/bn/unknown-slug', '/unknown']);

it('leaves the 404 of the signed-in areas as it was', function (string $path): void {
    expect(SiteFixtures::page($this->get($path)->assertNotFound())['component'])->toBe('error');
})->with(['/app/no-such-page', '/console/no-such-page', '/admin/no-such-page', '/build/assets/gone.js']);

it('shows no page for a picture that is not there: nobody sees it, and the signed-in page would ask who is reading', function (string $path): void {
    $answer = $this->get($path)->assertNotFound();

    expect((string) $answer->getContent())->not->toContain('data-page')->not->toContain('X-Inertia')
        ->and($answer->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($answer->headers->getCookies())->toBe([]);
})->with(['/media/0193b6f2-7c1a-7000-8000-000000000001', '/media/0193b6f2-7c1a-7000-8000-000000000001/480', '/brand/logo/0193b6f2-7c1a-7000-8000-000000000001']);
