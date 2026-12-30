<?php

declare(strict_types=1);

use App\Core\Directory\EmptyDoctorDirectory;
use App\Core\Directory\PublicDoctorDirectory;
use Illuminate\Support\Facades\DB;
use Tests\Support\ArrayDoctorWorld;
use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;
use Tests\Support\SiteFixturesSeo;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * plan-WP-10 decisions 7, 12 and 13 with T3: /sitemap.xml is an empty 404 until the website is open to search engines, and
 * then names every public address in every enabled language, once, with its twin, and with the day of publishing.
 */

const SITEMAP_FIXED = ['', '/services', '/faq', '/contact', '/emergency', '/blog', '/legal', '/legal/consent', '/doctors'];

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    app()->instance(PublicDoctorDirectory::class, new EmptyDoctorDirectory);
});

/**
 * The open sitemap: address without the host => day and languages, the hosts taken off too.
 *
 * @return array<string, array{day: string|null, alternates: array<string, string>}>
 */
function sitemapRead(): array
{
    SiteFixturesSeo::open();
    $found = [];
    foreach (SiteFixturesSeo::sitemap(test()->get('/sitemap.xml')->assertOk()) as $address => $entry) {
        expect($address)->toStartWith(SiteFixtures::PUBLIC_URL.'/');
        $found[substr($address, strlen(SiteFixtures::PUBLIC_URL))] = [
            'day' => $entry['day'],
            'alternates' => array_map(fn (string $href): string => str_replace(SiteFixtures::PUBLIC_URL, '', $href), $entry['alternates']),
        ];
    }

    return $found;
}

// ----- closed -----

it('is an empty 404 while the website is closed, and asks for no content', function (bool $sampleMode, bool $indexing): void {
    SiteFixtures::content();
    SiteFixturesSeo::cell($sampleMode, $indexing);
    $answer = null;
    $queries = SiteFixtures::queries(function () use (&$answer): void {
        $answer = $this->get('/sitemap.xml');
    });

    $answer->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    expect((string) $answer->getContent())->toBe('')
        ->and((string) $answer->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'cms_')))->toBe([]);
})->with(SiteFixturesSeo::closedCells());

// ----- open -----

it('is an XML file any cache may keep for as long as the setting says', function (int $seconds): void {
    SiteFixturesSeo::open();
    SiteFixtures::setting('site.feeds_max_age_seconds', $seconds);
    $answer = $this->get('/sitemap.xml')->assertOk();

    expect((string) $answer->headers->get('Content-Type'))->toStartWith('application/xml')
        ->and($answer->headers->get('Cache-Control'))->toBe("max-age={$seconds}, public")
        ->and($answer->headers->has('X-Robots-Tag'))->toBeFalse()
        ->and($answer->headers->has('Vary'))->toBeFalse()
        ->and($answer->headers->getCookies())->toBe([])
        ->and((string) $answer->getContent())->toStartWith('<?xml version="1.0" encoding="UTF-8"?>');

    // A switch back to closed is no later than that either.
    SiteFixturesSeo::cell(true, true);
    expect($this->get('/sitemap.xml')->assertNotFound()->headers->get('Cache-Control'))->toBe("max-age={$seconds}, public");
})->with([300, 0, 86400]);

it('names the fixed pages of an empty website in both languages, without a day', function (): void {
    $expected = [];
    foreach (SITEMAP_FIXED as $page) {
        foreach (['bn', 'en'] as $locale) {
            $expected["/{$locale}{$page}"] = ['day' => null, 'alternates' => ['bn' => "/bn{$page}", 'en' => "/en{$page}"]];
        }
    }

    expect(sitemapRead())->toEqual($expected);
});

it('names every live page, post and legal text with its Dhaka day, and its twin only where that is live', function (): void {
    foreach (['bn', 'en'] as $locale) {
        // 20:00 UTC on the 5th is the 6th in Dhaka.
        SiteFixturesCms::live('page', 'about', $locale, at: '2027-01-05 20:00:00+00');
        SiteFixturesCms::live('legal', 'privacy', $locale, at: '2027-01-07 05:00:00+00');
    }
    SiteFixturesCms::live('post', 'only-bangla', 'bn', at: '2027-01-08 05:00:00+00');
    // A slug of digits only: PHP makes a number of such an array key.
    SiteFixturesCms::live('post', '2027', 'en', at: '2027-01-09 05:00:00+00');

    $twins = fn (string $path): array => ['bn' => "/bn{$path}", 'en' => "/en{$path}"];
    expect(array_diff_key(sitemapRead(), array_flip(array_merge(...array_map(fn (string $page): array => ["/bn{$page}", "/en{$page}"], SITEMAP_FIXED)))))
        ->toEqual([
            '/bn/about' => ['day' => '2027-01-06', 'alternates' => $twins('/about')],
            '/en/about' => ['day' => '2027-01-06', 'alternates' => $twins('/about')],
            '/bn/legal/privacy' => ['day' => '2027-01-07', 'alternates' => $twins('/legal/privacy')],
            '/en/legal/privacy' => ['day' => '2027-01-07', 'alternates' => $twins('/legal/privacy')],
            '/bn/blog/only-bangla' => ['day' => '2027-01-08', 'alternates' => []],
            '/en/blog/2027' => ['day' => '2027-01-09', 'alternates' => []],
        ]);
});

it('gives the texts of the home page and the services page to those two addresses, never an address of their own', function (): void {
    SiteFixturesCms::live('page', 'home', 'bn', at: '2027-01-05 05:00:00+00');
    SiteFixturesCms::live('page', 'services', 'en', at: '2027-01-06 05:00:00+00');
    $found = sitemapRead();

    expect($found)->toHaveCount(2 * count(SITEMAP_FIXED))
        ->not->toHaveKey('/bn/home')
        ->and([$found['/bn']['day'], $found['/en']['day'], $found['/bn/services']['day'], $found['/en/services']['day']])
        ->toBe(['2027-01-05', null, null, '2027-01-06'])
        ->and($found['/bn']['alternates'])->toBe(['bn' => '/bn', 'en' => '/en']);
});

it('names nothing a visitor cannot open: a draft, a text of tomorrow, an unpublished one, a service, a question', function (): void {
    CmsFixtures::entry('post', 'a-draft', 'bn');
    $tomorrow = CmsFixtures::entry('page', 'of-tomorrow', 'bn');
    CmsFixtures::schedule($tomorrow, CmsFixtures::newest($tomorrow), SiteFixturesCms::in('1 day'));
    SiteFixturesCms::live('page', 'taken-back', 'bn');
    DB::table('cms_entries')->where('slug', 'taken-back')->update(['status' => 'archived']);
    SiteFixturesCms::live('service', 'video-call', 'bn');
    SiteFixturesCms::live('faq', 'paying', 'bn', ['blocks' => [SiteFixturesCms::faq('How?')]]);

    expect(sitemapRead())->toHaveCount(2 * count(SITEMAP_FIXED));
});

it('says when a text went live, not when it was last changed', function (): void {
    $entry = SiteFixturesCms::live('page', 'about', at: '2027-01-05 05:00:00+00');
    CmsFixtures::version($entry, ['title' => 'A later draft']);
    DB::table('cms_entries')->where('id', $entry->id)->update(['sort' => 7]);

    expect(sitemapRead()['/bn/about']['day'])->toBe('2027-01-05');
});

it('names every public doctor in both languages, without a day, and no hidden one', function (): void {
    $directory = SiteFixtures::siteFakeDoctors(2);
    $hidden = ArrayDoctorWorld::profile('Hidden Doctor', null, 9);
    $directory->add($hidden, public: false);
    $found = sitemapRead();

    foreach ([1, 2] as $number) {
        $path = '/doctors/'.SiteFixtures::doctorId($number);
        foreach (['bn', 'en'] as $locale) {
            expect($found["/{$locale}{$path}"])->toBe(['day' => null, 'alternates' => ['bn' => "/bn{$path}", 'en' => "/en{$path}"]]);
        }
    }
    expect($found)->toHaveCount(2 * count(SITEMAP_FIXED) + 4)
        ->and(implode(' ', array_keys($found)))->not->toContain($hidden->card->id);
});

it('names every public video under its own language with its Dhaka day and no twin, and the two lists as twins', function (): void {
    // 20:00 UTC on the 5th is the 6th in Dhaka.
    $bangla = Videos::public(['published_at' => '2027-01-05 20:00:00+00']);
    $english = Videos::public(['language' => 'en', 'published_at' => '2027-01-08 05:00:00+00']);
    $lists = ['bn' => '/bn/videos', 'en' => '/en/videos'];

    $found = sitemapRead();
    expect(array_filter($found, fn (string $path): bool => str_contains($path, '/videos'), ARRAY_FILTER_USE_KEY))->toEqual([
        '/bn/videos' => ['day' => null, 'alternates' => $lists],
        '/en/videos' => ['day' => null, 'alternates' => $lists],
        "/bn/videos/{$bangla->id}" => ['day' => '2027-01-06', 'alternates' => []],
        "/en/videos/{$english->id}" => ['day' => '2027-01-08', 'alternates' => []],
    ])->and($found)->toHaveCount(2 * count(SITEMAP_FIXED) + 4);
});

it('names no video, and no empty list of videos, that a visitor cannot open', function (Closure $change, array $left): void {
    $video = Videos::public();
    Videos::published();
    $change($video);

    expect(array_values(array_filter(array_keys(sitemapRead()), fn (string $path): bool => str_contains($path, '/videos'))))
        ->toEqualCanonicalizing(array_map(fn (string $path): string => str_replace('{video}', $video->id, $path), $left));
})->with([
    'videos in one language only' => [fn () => null, ['/bn/videos', '/bn/videos/{video}']],
    'made private' => [Videos::makePrivate(...), []],
    'taken off' => [Videos::takeOff(...), []],
    'videos switched off' => [fn () => SiteFixtures::setting('videos.enabled', false), []],
    'a language that is switched off' => [fn () => SiteFixtures::setting('lang.enabled', ['en']), []],
]);

it('takes the ids of the doctors one by one and only once', function (): void {
    SiteFixturesSeo::streamedDoctors([SiteFixtures::doctorId(1), SiteFixtures::doctorId(2), SiteFixtures::doctorId(3)]);

    expect(sitemapRead())->toHaveCount(2 * count(SITEMAP_FIXED) + 6);
});

it('names the enabled languages only, and no twin in one that is switched off', function (): void {
    SiteFixtures::content();
    SiteFixtures::setting('lang.enabled', ['bn']);
    $found = sitemapRead();

    expect(array_filter(array_keys($found), fn (string $path): bool => ! str_starts_with($path, '/bn')))->toBe([])
        ->and($found)->toHaveCount(count(SITEMAP_FIXED) + 4)
        ->and(array_filter(array_column($found, 'alternates')))->toBe([]);
});

it('asks the database the same number of times for few texts and for many', function (): void {
    $count = fn (): int => count(array_filter(SiteFixtures::queries(fn () => sitemapRead()), fn (string $sql): bool => str_contains($sql, 'cms_')));
    SiteFixturesCms::live('post', 'post-0');
    $few = $count();
    foreach (range(1, 12) as $number) {
        SiteFixturesCms::live('post', "post-{$number}", $number % 2 === 0 ? 'bn' : 'en');
    }

    expect($count())->toBe($few)->toBe(2);
});

it('names only addresses that open, each as the page itself names it', function (): void {
    SiteFixtures::content();
    SiteFixturesCms::live('page', 'only-bangla', 'bn');
    $this->withoutVite();
    Videos::public();
    Videos::public();
    SiteFixturesSeo::open();

    foreach (SiteFixturesSeo::sitemap($this->get('/sitemap.xml')->assertOk()) as $address => $entry) {
        $path = substr($address, strlen(SiteFixtures::PUBLIC_URL));
        $seo = SiteFixtures::page($this->get($path)->assertOk())['props']['seo'];
        expect([$seo['canonical'], $seo['robots'], array_column($seo['alternates'], 'href', 'locale')])
            ->toBe([$address, 'index, follow', $entry['alternates']], $path);
    }
});

// ----- addresses -----

it('takes every address from APP_URL, never from the request, and writes it as XML', function (): void {
    SiteFixtures::content();
    SiteFixturesSeo::open();
    config(['app.url' => 'https://www.dorodi-site.test/a&b', 'trustedproxy.proxies' => ['127.0.0.1']]);

    $answer = $this->withHeaders(['X-Forwarded-Host' => 'evil.example', 'Referer' => 'https://evil.example/x'])->get('http://evil.example/sitemap.xml?u=evil.example')->assertOk();
    $found = SiteFixturesSeo::sitemap($answer);

    expect($answer->headers."\n".$answer->getContent())->not->toContain('evil.example')
        ->and($found)->toHaveKey('https://www.dorodi-site.test/a&b/bn/about')
        ->and($found['https://www.dorodi-site.test/a&b/bn/about']['alternates']['en'])->toBe('https://www.dorodi-site.test/a&b/en/about');
});
