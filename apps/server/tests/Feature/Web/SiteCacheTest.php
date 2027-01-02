<?php

declare(strict_types=1);

use App\Modules\Admin\Actions\PublishCmsVersion;
use App\Modules\Admin\Models\CmsEntry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;

/*
 * plan-WP-10 decision 7: a page is asked for again every time and sent only when it changed. The tests run with the
 * array cache, so this file names a real file store (repo CLAUDE.md trap). But inside the RefreshDatabase transaction the
 * settings cache reads through and stores nothing: a page from a FILLED cache is proven in
 * tests/Feature/Schema/Concurrency/SiteCacheCommittedTest.php. The cases here hold the headers and the bodies.
 */

beforeEach(function (): void {
    $this->store = storage_path('framework/testing/site-cache');
    File::deleteDirectory($this->store);
    config(['cache.default' => 'file', 'cache.stores.file.path' => $this->store, 'cache.stores.file.lock_path' => $this->store]);
    Cache::purge('file');
    $this->clock = SiteFixtures::boot();
    SiteFixtures::content();
});

afterEach(function (): void {
    File::deleteDirectory($this->store);
});

it('lets the browser keep a page and ask again, never a shared cache', function (string $address): void {
    $answer = $this->get($address)->assertOk();
    $cache = (string) $answer->headers->get('Cache-Control');

    expect($cache)->toContain('private')->toContain('no-cache')
        ->and($cache)->not->toContain('public')->not->toContain('max-age')->not->toContain('no-store')
        ->and($answer->headers->get('ETag'))->toBe('"'.hash('xxh128', (string) $answer->getContent()).'"')
        ->and((string) $answer->headers->get('Vary'))->toContain('X-Inertia');
    // The one page that may be kept without asking again: who to call must open with our server away (plan-WP-15; EmergencyPageTest).
})->with(array_map(fn (array $page): string => $page[0], array_values(array_diff_key(SiteFixtures::PAGES, ['site.emergency' => true]))));

it('answers 304 with no body to a browser that holds this page, also when a proxy weakened the tag', function (string $prefix): void {
    $tag = (string) $this->get('/bn')->headers->get('ETag');

    $again = $this->withHeaders(['If-None-Match' => $prefix.$tag])->get('/bn');

    expect($again->getStatusCode())->toBe(304)
        ->and((string) $again->getContent())->toBe('')
        ->and($again->headers->getCookies())->toBe([])
        ->and($again->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
})->with(['strong' => '', 'weak' => 'W/']);

it('sends the page again when anything on it changed', function (Closure $change): void {
    $tag = (string) $this->get('/bn')->headers->get('ETag');

    $change($this);
    $after = $this->withHeaders(['If-None-Match' => $tag])->get('/bn');

    expect($after->getStatusCode())->toBe(200)
        ->and($after->headers->get('ETag'))->not->toBe($tag);
})->with([
    'the brand name' => [fn () => SiteFixtures::setting('brand.name_bn', 'নতুন নাম')],
    'sample mode' => [fn () => SiteFixtures::setting('system.sample_mode', false)],
    'low data' => [fn (object $test) => $test->withUnencryptedCookie('dorodi_low_data', '1')],
    'large text' => [fn (object $test) => $test->withUnencryptedCookie('dorodi_large_text', '1')],
    'the theme' => [fn (object $test) => $test->withUnencryptedCookie('appearance', 'dark')],
]);

it('sends a page again at once when its next version is published, and the pages that show it too', function (): void {
    $post = CmsEntry::query()->where(['kind' => 'post', 'slug' => 'first-post', 'locale' => 'bn'])->sole();
    $tags = [];
    foreach (['/bn/blog/first-post', '/bn/blog', '/bn'] as $address) {
        $tags[$address] = (string) $this->get($address)->assertOk()->headers->get('ETag');
    }
    $ask = fn (string $address): TestResponse => $this->withHeaders(['If-None-Match' => $tags[$address]])->get($address);

    $next = CmsFixtures::version($post, ['title' => 'The next title']);
    foreach (array_keys($tags) as $address) {
        expect($ask($address)->getStatusCode())->toBe(304, "{$address} after a draft was saved");
    }

    app(PublishCmsVersion::class)->handle($post->id, $next->id);
    foreach ($tags as $address => $tag) {
        $answer = $ask($address);
        expect($answer->getStatusCode())->toBe(200, "{$address} after the publish")
            ->and($answer->headers->get('ETag'))->not->toBe($tag)
            ->and((string) $answer->getContent())->toContain('The next title');
    }
});

it('gives a full load and an in-page visit of one address different tags', function (): void {
    $page = $this->get('/bn');
    $visit = $this->withHeaders(SiteFixtures::visit())->get('/bn')->assertOk();

    expect($visit->headers->get('X-Inertia'))->toBe('true')
        ->and($visit->headers->get('ETag'))->not->toBeNull()
        ->and($visit->headers->get('ETag'))->not->toBe($page->headers->get('ETag'))
        ->and((string) $visit->headers->get('Vary'))->toContain('X-Inertia');
});

it('gives the same body whoever asked before, in any order', function (): void {
    $bn = (string) $this->get('/bn')->getContent();
    $en = (string) $this->get('/en')->getContent();
    expect($en)->not->toBe($bn);

    $this->withUnencryptedCookies(['locale' => 'en', 'dorodi_low_data' => '1'])->get('/bn')->assertOk();
    $this->withUnencryptedCookies(['locale' => 'bn', 'dorodi_large_text' => '1'])->get('/en')->assertOk();
    $this->get('/');
    $this->unencryptedCookies = [];

    expect((string) $this->get('/bn')->getContent())->toBe($bn)
        ->and((string) $this->get('/en')->getContent())->toBe($en);
});

it('puts no tag on a 404 and lets nobody keep it', function (string $address): void {
    $answer = $this->get($address)->assertNotFound();

    expect($answer->headers->has('ETag'))->toBeFalse()
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-cache')->toContain('private');
})->with(['/bn/no-such-page', '/bn/a/b/c']);
