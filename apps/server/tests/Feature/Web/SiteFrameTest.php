<?php

declare(strict_types=1);

use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SiteLinks;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * What stands around every page of the website: the frame (menu, footer, language links) and the head (plan-WP-10
 * decisions 6, 11, 12, 14, 19 and 29, lead decisions K1 and K6). The pages of round 2 get both from SiteProps::page(), the error
 * page from SiteProps::error(), which on a 500 or 503 reads nothing: the database may be what failed.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
});

/** A live CMS entry of one language. */
function siteFrameLive(string $kind, string $slug, string $locale = 'bn'): void
{
    $entry = CmsFixtures::entry($kind, $slug, $locale);
    CmsFixtures::publish($entry, CmsFixtures::newest($entry));
}

/**
 * A page of the website that a test makes up, asked in one language.
 *
 * @param  array<string, string>  $languageHrefs
 */
function siteFramePage(Seo $seo, string $locale = 'bn', array $languageHrefs = [], string $query = ''): TestResponse
{
    Route::middleware('site')->get('{locale}/_site-test/framed', fn (Request $request, SiteProps $props) => Inertia::render('website/home', [
        ...$props->page($request, $seo, $languageHrefs),
    ]));

    return test()->get("/{$locale}/_site-test/framed{$query}")->assertOk();
}

/** @param  list<array{href: string, labelKey: string}>  $links */
function siteFrameHrefs(array $links): array
{
    return array_column($links, 'href', 'labelKey');
}

/** The website is open to search engines. */
function siteFrameOpen(): void
{
    SiteFixtures::setting('system.sample_mode', false);
    SiteFixtures::setting('site.indexing_enabled', true);
}

/** A full Seo value of the blog; $over changes it. */
function siteFrameSeo(mixed ...$over): Seo
{
    return new Seo(...[
        'title' => 'Health blog', 'description' => 'Plain words about health.', 'canonical' => '/bn/blog',
        'alternates' => ['bn' => '/bn/blog', 'en' => '/en/blog'], ...$over,
    ]);
}

// ----- the frame -----

it('sends the frame of a page: fixed links, and a CMS page only while it is live in this language', function (): void {
    siteFrameLive('page', 'how-it-works');
    siteFrameLive('page', 'about');
    siteFrameLive('page', 'perks', 'en');
    siteFrameLive('legal', 'privacy');
    CmsFixtures::entry('page', 'careers', 'bn');

    $site = SiteFixtures::page(siteFramePage(siteFrameSeo()))['props']['site'];

    expect(array_keys($site))->toEqualCanonicalizing(['homeHref', 'menu', 'footer', 'languageHrefs', 'signInHref', 'bookHref', 'supportPhone'])
        ->and($site['supportPhone'])->toBeNull()
        ->and($site['homeHref'])->toBe('/bn')
        ->and($site['signInHref'])->toBe('/app/sign-in')
        ->and($site['bookHref'])->toBe('/bn/doctors')
        ->and(siteFrameHrefs($site['menu']))->toBe([
            'nav.website.find_doctor' => '/bn/doctors',
            'nav.website.services' => '/bn/services',
            'nav.website.how_it_works' => '/bn/how-it-works',
            'nav.website.faq' => '/bn/faq',
            'nav.website.blog' => '/bn/blog',
        ])
        ->and(array_column($site['footer'], 'titleKey'))->toBe(['nav.footer.col.service', 'nav.footer.col.company', 'nav.footer.col.help', 'nav.footer.col.legal'])
        ->and(array_map(fn (array $column): array => siteFrameHrefs($column['links']), $site['footer']))->toBe([
            ['nav.website.find_doctor' => '/bn/doctors', 'nav.website.services' => '/bn/services', 'nav.website.how_it_works' => '/bn/how-it-works'],
            ['nav.footer.about' => '/bn/about'],
            ['nav.website.faq' => '/bn/faq', 'nav.website.blog' => '/bn/blog', 'nav.footer.contact' => '/bn/contact', 'nav.footer.hospitals' => '/bn/emergency'],
            ['nav.footer.legal' => '/bn/legal', 'nav.footer.consent' => '/bn/legal/consent', 'nav.footer.privacy' => '/bn/legal/privacy'],
        ]);
});

it('has the telephone of our support in the footer once an admin has typed it', function (): void {
    SiteFixtures::setting('brand.support_phone', '09612-345678');

    expect(SiteFixtures::page(siteFramePage(siteFrameSeo()))['props']['site']['supportPhone'])->toBe('09612-345678');
});

it('keeps the order of lead decision K1 when every page is live', function (): void {
    foreach (['perks', 'for-doctors', 'how-it-works'] as $slug) {
        siteFrameLive('page', $slug, 'en');
    }

    expect(array_column(app(SiteLinks::class)->frame('en')['menu'], 'labelKey'))->toBe([
        'nav.website.find_doctor', 'nav.website.services', 'nav.website.how_it_works', 'nav.website.faq',
        'nav.website.for_doctors', 'nav.website.perks', 'nav.website.blog',
    ]);
});

it('shows the health videos last in the menu and last under help, only while one is public in this language', function (): void {
    $words = fn (string $locale): array => [
        array_column(app(SiteLinks::class)->frame($locale)['menu'], 'href', 'labelKey'),
        array_column(array_column(app(SiteLinks::class)->frame($locale)['footer'], 'links', 'titleKey')['nav.footer.col.help'], 'href', 'labelKey'),
    ];
    $video = Videos::published();
    foreach ($words('bn') as $links) {
        expect($links)->not->toHaveKey('nav.patient.videos');
    }

    DB::table('health_videos')->where('id', $video->id)->update(['is_public' => true]);
    foreach ($words('bn') as $links) {
        expect(array_key_last($links))->toBe('nav.patient.videos')->and(array_last($links))->toBe('/bn/videos');
    }
    foreach ($words('en') as $links) {
        expect($links)->not->toHaveKey('nav.patient.videos');
    }

    SiteFixtures::setting('videos.enabled', false);
    foreach ($words('bn') as $links) {
        expect($links)->not->toHaveKey('nav.patient.videos');
    }
});

it('leaves a column with no link out, and a page of another work package until its route exists', function (): void {
    expect(array_column(app(SiteLinks::class)->frame('bn')['footer'], 'titleKey'))->not->toContain('nav.footer.col.company');

    Route::get('{locale}/partners', fn (): string => '')->name('site.partners');
    Route::getRoutes()->refreshNameLookups();
    $company = array_column(app(SiteLinks::class)->frame('bn')['footer'], 'links', 'titleKey')['nav.footer.col.company'];

    expect($company)->toBe([['href' => '/bn/partners', 'labelKey' => 'nav.footer.partners']]);
});

it('reads the menu in three queries, two while videos are switched off, and the fixed links in none', function (): void {
    // The settings come from their cache in production.
    $reads = fn (): array => array_filter(SiteFixtures::queries(fn () => app(SiteLinks::class)->frame('bn')), fn (string $sql): bool => ! str_contains($sql, 'setting'));

    expect($reads())->toHaveCount(3);
    SiteFixtures::setting('videos.enabled', false);
    expect($reads())->toHaveCount(2)
        ->and(SiteFixtures::queries(fn () => SiteLinks::fixed('bn')))->toBe([])
        ->and(SiteLinks::fixed('bn'))->toBe(app(SiteLinks::class)->frame('bn'));
});

it('links the buttons of other work packages once their routes exist', function (): void {
    expect(SiteLinks::seeDoctorNow())->toBeNull()
        // The sign-up of doctors is there since WP-11.
        ->and(SiteLinks::doctorSignUp())->toBe('/console/sign-up')
        // The booking of a doctor is there since WP-12.
        ->and(SiteLinks::book(SiteFixtures::DOCTOR))->toBe('/app/book/'.SiteFixtures::DOCTOR);

    Route::get('/app/instant', fn (): string => '')->name(SiteLinks::INSTANT_ROUTE);
    Route::getRoutes()->refreshNameLookups();

    expect(SiteLinks::seeDoctorNow())->toBe('/app/instant');
});

it('points each enabled language at this page, at the address the page names, or at the home of that language', function (Seo $seo, array $given, array $hrefs): void {
    expect(SiteFixtures::page(siteFramePage($seo, 'bn', $given))['props']['site']['languageHrefs'])->toBe($hrefs);
})->with([
    'both live' => [fn () => siteFrameSeo(), [], ['bn' => '/bn/blog', 'en' => '/en/blog']],
    'no twin' => [fn () => siteFrameSeo(canonical: '/bn/about', alternates: ['bn' => '/bn/about']), [], ['bn' => '/bn/about', 'en' => '/en']],
    'no alternates at all' => [fn () => siteFrameSeo(canonical: '/bn/about', alternates: []), [], ['bn' => '/bn/about', 'en' => '/en']],
    'the page names one' => [fn () => siteFrameSeo(alternates: []), ['en' => '/en/blog'], ['bn' => '/bn/blog', 'en' => '/en/blog']],
]);

it('leaves a language out that is switched off, in the switch and in the head', function (): void {
    SiteFixtures::setting('lang.enabled', ['bn']);
    $props = SiteFixtures::page(siteFramePage(siteFrameSeo()))['props'];

    expect($props['site']['languageHrefs'])->toBe(['bn' => '/bn/blog'])
        ->and($props['seo']['alternates'])->toBe([]);
});

it('never puts what a visitor typed into the frame or the head', function (): void {
    $props = SiteFixtures::page(siteFramePage(siteFrameSeo(), query: '?q=typed-words&next=//evil.example'))['props'];

    expect(json_encode([$props['site'], $props['seo']]))->not->toContain('typed-words')->not->toContain('evil');
});

// ----- the head -----

it('sends the head with full addresses of the configured host', function (): void {
    siteFrameOpen();
    $seo = SiteFixtures::page(siteFramePage(siteFrameSeo(ogType: 'article', image: '/media/x/960', structuredData: '{"@type":"BlogPosting"}')))['props']['seo'];

    expect($seo)->toBe([
        'title' => 'Health blog',
        'description' => 'Plain words about health.',
        'canonical' => SiteFixtures::PUBLIC_URL.'/bn/blog',
        'robots' => 'index, follow',
        'alternates' => [['locale' => 'bn', 'href' => SiteFixtures::PUBLIC_URL.'/bn/blog'], ['locale' => 'en', 'href' => SiteFixtures::PUBLIC_URL.'/en/blog']],
        'ogType' => 'article',
        'ogImage' => SiteFixtures::PUBLIC_URL.'/media/x/960',
        'structuredData' => '{"@type":"BlogPosting"}',
    ]);
});

it('is indexed only when the website is open and the page says so; structured data goes only with an indexed page', function (bool $open, bool $page, string $robots, bool $data): void {
    if ($open) {
        siteFrameOpen();
    }
    $seo = SiteFixtures::page(siteFramePage(siteFrameSeo(mayBeIndexed: $page, structuredData: '{"a":1}')))['props']['seo'];

    expect($seo['robots'])->toBe($robots)->and($seo['structuredData'] !== null)->toBe($data);
})->with([
    [true, true, 'index, follow', true],
    [true, false, 'noindex, follow', false],
    [false, true, 'noindex, nofollow', false],
    [false, false, 'noindex, nofollow', false],
]);

it('sends no alternate for a page without a twin, and the default picture and the title where nothing better is there', function (): void {
    $seo = SiteFixtures::page(siteFramePage(new Seo('About us', ' ', '/bn/about', ['bn' => '/bn/about'])))['props']['seo'];

    expect($seo['alternates'])->toBe([])
        ->and($seo['description'])->toBe('About us')
        ->and($seo['ogImage'])->toBe(SiteFixtures::PUBLIC_URL.'/brand/og-default.png')
        ->and($seo['structuredData'])->toBeNull();
});

it('takes the first text that says something', function (): void {
    expect(Seo::first(null, '  ', ' The summary ', 'Words'))->toBe('The summary')
        ->and(Seo::first(null, ''))->toBe('');
});

it('refuses a head that is not safe to print or has no title', function (Closure $make): void {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'no title' => [fn () => new Seo(' ')],
    'structured data that could close its block' => [fn () => siteFrameSeo(structuredData: '{"a":"</script>"}')],
    'structured data that is no JSON' => [fn () => siteFrameSeo(structuredData: 'alert(1)')],
    'an unknown type' => [fn () => siteFrameSeo(ogType: 'profile')],
    'a picture elsewhere' => [fn () => siteFrameSeo(image: 'https://evil.example/x.png')],
    'a picture elsewhere, no scheme' => [fn () => siteFrameSeo(image: '//evil.example/x.png')],
]);

it('refuses a canonical address or an alternate that is no page of the website', function (Seo $seo): void {
    expect(fn () => $seo->toArray(['bn', 'en'], true))->toThrow(InvalidArgumentException::class);
})->with([
    'another surface' => [fn () => siteFrameSeo(canonical: '/admin')],
    'another host' => [fn () => siteFrameSeo(canonical: '//evil.example')],
    'an alternate without a language' => [fn () => siteFrameSeo(alternates: ['bn' => '/blog', 'en' => '/en/blog'])],
]);

// ----- the printed head -----

/*
 * One list for both halves of the head: kit/test/fixtures/site-head.json. This test holds Blade to it, vitest holds the
 * browser half (site/server-head.ts) to the same file, so a tag or a mark that only one half knows fails.
 */
it('prints the head on the first load, each tag with the mark the browser half keeps in step', function (string $case, bool $open): void {
    $fixture = json_decode((string) file_get_contents(resource_path('js/kit/test/fixtures/site-head.json')), true, flags: JSON_THROW_ON_ERROR);
    ['seo' => $prop, 'tags' => $tags] = $fixture['cases'][$case];
    if ($open) {
        siteFrameOpen();
    }
    $links = $prop['canonical'] === null ? ['canonical' => null, 'alternates' => []] : [];
    $answer = siteFramePage(siteFrameSeo(...[
        ...$links, 'title' => $prop['title'], 'description' => $prop['description'], 'ogType' => $prop['ogType'],
        'structuredData' => $prop['structuredData'],
    ]), 'en');
    $html = (string) $answer->getContent();
    preg_match_all('~<(?:title|meta|link|script)\b[^<>]*\bdata-inertia="[^\n]*~', $html, $printed);

    expect($fixture['brand'])->toBe('Dorodi')
        ->and(SiteFixtures::page($answer)['props']['seo'])->toBe($prop)
        ->and(array_map(trim(...), $printed[0]))->toBe($tags)
        ->and(substr_count($html, '<title'))->toBe(1);
})->with([
    'every tag, with characters that mean something in HTML' => ['full', true],
    'only the tags no page is without' => ['bare', false],
]);

it('prints what an editor wrote as text, never as a tag', function (): void {
    $attack = '"><script>alert(1)</script>';
    $html = (string) siteFramePage(siteFrameSeo(title: "T{$attack}", description: "D{$attack}"))->getContent();

    expect($html)->not->toContain('<script>alert(1)')
        ->and($html)->toContain('<title data-inertia="title">T&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt; - ')
        ->and($html)->toContain('content="D&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;" data-inertia="description"');
});

it('tells a reader without JavaScript who we are, the emergency number and where to sign in', function (): void {
    $html = (string) siteFramePage(siteFrameSeo(), 'en')->getContent();
    preg_match('#<noscript>(.*?)</noscript>#s', $html, $noscript);

    expect($noscript[1] ?? '')->toContain('Dorodi')->toContain('<a href="tel:999">Emergency? Call 999</a>')->toContain('<a href="/app/sign-in">Sign in</a>');
});

it('leaves the head of a page without a head value as it was: one title, no tag of the website', function (): void {
    Route::middleware('web')->get('/_site-test/other', fn () => Inertia::render('error', ['status' => 404]));
    $html = (string) $this->get('/_site-test/other')->assertOk()->getContent();

    expect(substr_count($html, '<title'))->toBe(1)
        ->and($html)->not->toContain('og:title')->not->toContain('<noscript>')->not->toContain('rel="canonical"');
});

// ----- the error page -----

it('gives the 404 the menu, the homes as language links and a head that names no address', function (): void {
    siteFrameLive('page', 'about');
    $props = SiteFixtures::page($this->get('/en/no-such-page?q=typed-words')->assertNotFound())['props'];

    expect($props['site']['languageHrefs'])->toBe(['bn' => '/bn', 'en' => '/en'])
        ->and($props['site']['homeHref'])->toBe('/en')
        ->and(siteFrameHrefs($props['site']['menu'])['nav.website.find_doctor'])->toBe('/en/doctors')
        ->and($props['seo'])->toBe([
            'title' => 'We could not find this page',
            'description' => 'The link may be old, or the page has moved.',
            'canonical' => null,
            'robots' => 'noindex, nofollow',
            'alternates' => [],
            'ogType' => 'website',
            'ogImage' => SiteFixtures::PUBLIC_URL.'/brand/og-default.png',
            'structuredData' => null,
        ]);
});

it('stays closed to search engines on an error page of an open website', function (): void {
    siteFrameOpen();
    $answer = $this->get('/bn/no-such-page')->assertNotFound();

    expect(SiteFixtures::page($answer)['props']['seo']['robots'])->toBe('noindex, nofollow')
        ->and((string) $answer->getContent())->toContain('<meta name="robots" content="noindex, nofollow" data-inertia="robots">')
        ->not->toContain('rel="canonical"')->not->toContain('og:url');
});

it('asks the CMS for the menu of a 404, and for nothing on a 500 or 503', function (int $status, int $reads): void {
    config(['app.debug' => false]);
    siteFrameLive('page', 'how-it-works');
    Route::middleware('site')->get('{locale}/_site-test/fails', fn () => abort($status));

    $props = [];
    $queries = SiteFixtures::queries(function () use (&$props, $status): void {
        $props = SiteFixtures::page($this->get('/bn/_site-test/fails')->assertStatus($status))['props'];
    });

    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'cms_')))->toHaveCount($reads)
        ->and(array_key_exists('nav.website.how_it_works', siteFrameHrefs($props['site']['menu'])))->toBe($reads > 0)
        ->and(siteFrameHrefs($props['site']['menu'])['nav.website.find_doctor'])->toBe('/bn/doctors');
})->with([[404, 2], [500, 0], [503, 0]]);

it('still shows the page of the website when the database is gone', function (int $status): void {
    config(['app.debug' => false]);
    Route::middleware('site')->get('{locale}/_site-test/gone', function () use ($status): never {
        DB::connection()->beforeExecuting(fn () => throw new RuntimeException('the database is gone'));
        abort($status);
    });

    $page = SiteFixtures::page($this->get('/bn/_site-test/gone')->assertStatus($status));

    expect($page['component'])->toBe('website/error')
        ->and($page['props']['site'])->toMatchArray(SiteLinks::fixed('bn'));
})->with([404, 500, 503]);

it('still shows the page of a failure when the public address is not usable', function (): void {
    config(['app.debug' => false]);
    Route::middleware('site')->get('{locale}/_site-test/address', function (): string {
        config(['app.url' => '']);

        return SiteUrl::full('site.home', 'bn');
    });

    $page = SiteFixtures::page($this->get('/bn/_site-test/address')->assertStatus(500));

    expect($page['component'])->toBe('website/error')->and($page['props']['seo']['ogImage'])->toBe('/brand/og-default.png');
});
