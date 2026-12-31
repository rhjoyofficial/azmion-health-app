<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Ui\BrandTheme;
use App\Modules\Web\Support\SeoJson;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;
use Tests\Support\SiteFixturesSeo;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * plan-WP-10 decisions 9, 11, 12 and 14: what a search engine or a link preview finds in the first HTML of every page.
 * The promise tested hardest: until sample mode is off AND indexing is on, nothing of the website can be indexed, whatever
 * is asked; and no address in a head comes from the request.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    SiteFixtures::content();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** The address of every page, by the name of its route. */
function siteSeoPages(): array
{
    return array_map(fn (array $page): array => [$page[0]], SiteFixtures::PAGES);
}

/** The first HTML of a page that opens. */
function siteSeoHtml(string $address): string
{
    return (string) test()->get($address)->assertOk()->getContent();
}

/** One attribute of the one element an XPath finds. */
function siteSeoOne(string $html, string $path, string $attribute): string
{
    $found = SiteFixturesSeo::find($html, $path);
    expect($found)->toHaveCount(1, $path);

    return $found[0]->getAttribute($attribute);
}

/** The structured data of a page of the open website. */
function siteSeoData(string $address): ?array
{
    SiteFixturesSeo::open();

    return SiteFixturesSeo::structured(siteSeoHtml($address));
}

/** A FAQ topic with these questions. */
function siteSeoFaq(string $slug, array ...$blocks): void
{
    SiteFixturesCms::live('faq', $slug, version: ['title' => "Topic {$slug}", 'blocks' => $blocks]);
}

// ----- the printed head -----

it('prints one title, one description, one canonical and one robots line, each marked for the browser half', function (string $address): void {
    SiteFixturesSeo::open();
    $html = siteSeoHtml($address);

    $title = SiteFixturesSeo::find($html, '//title');
    expect($title)->toHaveCount(1)
        ->and($title[0]->getAttribute('data-inertia'))->toBe('title')
        ->and($title[0]->textContent)->toEndWith(' - '.BrandTheme::for(Request::create('/'))->nameBn)
        ->and(trim(siteSeoOne($html, '//meta[@name="description"]', 'content')))->not->toBe('')
        ->and(siteSeoOne($html, '//meta[@name="description"]', 'data-inertia'))->toBe('description')
        ->and(siteSeoOne($html, '//link[@rel="canonical"]', 'href'))->toBe(SiteFixtures::PUBLIC_URL.$address)
        ->and(siteSeoOne($html, '//link[@rel="canonical"]', 'data-inertia'))->toBe('canonical')
        ->and(siteSeoOne($html, '//meta[@property="og:url"]', 'content'))->toBe(SiteFixtures::PUBLIC_URL.$address)
        ->and(siteSeoOne($html, '//meta[@name="robots"]', 'content'))->toBe('index, follow')
        ->and(siteSeoOne($html, '//meta[@name="robots"]', 'data-inertia'))->toBe('robots')
        ->and(siteSeoOne($html, '//meta[@property="og:image"]', 'content'))->toStartWith(SiteFixtures::PUBLIC_URL.'/');
})->with(siteSeoPages());

it('names the other language only where the same address is live there', function (): void {
    SiteFixturesCms::live('post', 'only-bangla');
    $alternates = fn (string $address): array => array_map(
        fn (DOMElement $link): string => $link->getAttribute('hreflang').' '.$link->getAttribute('href'),
        SiteFixturesSeo::find(siteSeoHtml($address), '//link[@rel="alternate"]'),
    );
    $both = ['bn '.SiteFixtures::PUBLIC_URL.'/bn/blog/first-post', 'en '.SiteFixtures::PUBLIC_URL.'/en/blog/first-post'];

    expect($alternates('/bn/blog/first-post'))->toBe($both)
        ->and($alternates('/en/blog/first-post'))->toBe($both)
        ->and($alternates('/bn/blog/only-bangla'))->toBe([]);

    DB::table('cms_entries')->where('slug', 'first-post')->where('locale', 'en')->update(['status' => 'draft']);
    expect($alternates('/bn/blog/first-post'))->toBe([]);

    SiteFixtures::setting('lang.enabled', ['bn']);
    expect($alternates('/bn/faq'))->toBe([]);
});

it('describes the consent page in words of its own, not with its title', function (): void {
    $html = siteSeoHtml('/en/legal/consent');

    expect(siteSeoOne($html, '//meta[@name="description"]', 'content'))->toBe('Patients are asked to agree to each text when it is needed: when they open an account, book a consult, join the call of somebody else, go to another doctor, send a prescription to a pharmacy, join a family, add a caregiver or look after an adult dependant.')
        ->and(siteSeoOne(siteSeoHtml('/bn/legal/consent'), '//meta[@name="description"]', 'content'))->toBe('প্রতিটি লেখায় রোগীর সম্মতি চাওয়া হয় যখন সেটি দরকার: অ্যাকাউন্ট খোলা, পরামর্শ বুক করা, অন্যের কলে যোগ দেওয়া, আরেকজন ডাক্তারের কাছে যাওয়া, ফার্মেসিতে প্রেসক্রিপশন পাঠানো, পরিবারে যোগ দেওয়া, দেখাশোনাকারী যুক্ত করা বা প্রাপ্তবয়স্ক নির্ভরশীলের দায়িত্ব নেওয়ার সময়।');
});

it('shows a link preview a PNG of 1200 by 630 where a page has no picture', function (): void {
    $file = base_path('public/brand/og-default.png');
    expect(is_file($file))->toBeTrue()
        ->and(array_slice((array) getimagesize($file), 0, 3))->toBe([1200, 630, IMAGETYPE_PNG])
        ->and(filesize($file))->toBeLessThan(100 * 1024)
        ->and(siteSeoOne(siteSeoHtml('/bn/about'), '//meta[@property="og:image"]', 'content'))->toBe(SiteFixtures::PUBLIC_URL.'/brand/og-default.png');
});

// ----- the four cells -----

dataset('site seo cells', SiteFixturesSeo::CELLS);

it('lets a page into a search engine in one cell of four only', function (bool $sampleMode, bool $indexing, bool $open, string $address): void {
    SiteFixturesSeo::cell($sampleMode, $indexing);
    $answer = $this->get($address)->assertOk();
    $visit = $this->withHeaders(SiteFixtures::visit())->get($address)->assertOk();
    $robots = $open ? 'index, follow' : 'noindex, nofollow';

    expect(siteSeoOne((string) $answer->getContent(), '//meta[@name="robots"]', 'content'))->toBe($robots)
        ->and($answer->headers->get('X-Robots-Tag'))->toBe($open ? null : 'noindex, nofollow')
        ->and($visit->json('props.seo.robots'))->toBe($robots)
        ->and($visit->headers->get('X-Robots-Tag'))->toBe($open ? null : 'noindex, nofollow');
    if (! $open) {
        expect(SiteFixturesSeo::structured((string) $answer->getContent()))->toBeNull()
            ->and($visit->json('props.seo.structuredData'))->toBeNull();
    }
})->with('site seo cells')->with(siteSeoPages());

it('keeps every other answer out while the website is closed', function (bool $sampleMode, bool $indexing, bool $open, Closure $ask, int $status, bool $isPage): void {
    SiteFixturesSeo::cell($sampleMode, $indexing);
    $answer = $ask($this);

    expect($answer->getStatusCode())->toBe($status)
        ->and($answer->headers->get('X-Robots-Tag'))->toBe($open ? null : 'noindex, nofollow');
    // An error page has a head too, and is no page for a search engine even when the website is open.
    if ($isPage && $status >= 400) {
        expect(siteSeoOne((string) $answer->getContent(), '//meta[@name="robots"]', 'content'))->toBe('noindex, nofollow')
            ->and(SiteFixturesSeo::structured((string) $answer->getContent()))->toBeNull();
    }
})->with('site seo cells')->with([
    'a 404' => [fn (object $test): TestResponse => $test->get('/bn/no-such-page'), 404, true],
    'a 404 no route knows' => [fn (object $test): TestResponse => $test->get('/bn/a/b/c'), 404, true],
    'a doctor nobody may see' => [fn (object $test): TestResponse => $test->get('/bn/doctors/'.SiteFixtures::doctorId(9)), 404, true],
    'a 429' => [function (object $test): TestResponse {
        SiteFixtures::setting('rate_limits.site', [1, 1]);
        $test->get('/bn');

        return $test->get('/bn');
    }, 429, true],
    'a 500' => [function (object $test): TestResponse {
        config(['app.debug' => false]);
        Route::middleware('site')->get('/{locale}/_site-test/broken', fn () => throw new RuntimeException('planted failure'));

        return $test->get('/bn/_site-test/broken');
    }, 500, true],
    'the redirect of the bare address' => [fn (object $test): TestResponse => $test->get('/'), 302, false],
    'a stale cursor' => [fn (object $test): TestResponse => $test->get('/bn/blog?cursor=nothing-here'), 302, false],
    'a page the browser holds' => [function (object $test): TestResponse {
        $tag = (string) $test->get('/bn')->headers->get('ETag');

        return $test->withHeaders(['If-None-Match' => $tag])->get('/bn');
    }, 304, true],
    'the doctor list' => [fn (object $test): TestResponse => $test->get('/bn/doctors'), 200, true],
    'a doctor' => [fn (object $test): TestResponse => $test->get('/bn/doctors/'.SiteFixtures::DOCTOR), 200, true],
    'a picture' => [fn (object $test): TestResponse => $test->get('/media/'.CmsFixtures::liveImage()->id), 200, false],
    'a picture that is not there' => [fn (object $test): TestResponse => $test->get('/media/'.SiteFixtures::DOCTOR.'/960'), 404, false],
    'a logo that is not there' => [fn (object $test): TestResponse => $test->get('/brand/logo/'.SiteFixtures::DOCTOR), 404, false],
]);

it('keeps a list with any parameter out of an open website too, but not one topic', function (string $query, string $robots, string $canonical): void {
    $post = SiteFixturesCms::live('post', 'heart-post');
    SiteFixtures::putTopics($post, SiteFixtures::topic('heart'));
    SiteFixturesSeo::open();
    $html = siteSeoHtml("/bn/blog{$query}");

    expect(siteSeoOne($html, '//meta[@name="robots"]', 'content'))->toBe($robots)
        ->and(siteSeoOne($html, '//link[@rel="canonical"]', 'href'))->toBe(SiteFixtures::PUBLIC_URL.$canonical)
        ->and(SiteFixturesSeo::structured($html))->toBeNull();
})->with([
    ['?topic=heart', 'index, follow', '/bn/blog?topic=heart'],
    ['?topic=heart&page=2', 'noindex, follow', '/bn/blog'],
    ['?cursor=heart-post', 'noindex, follow', '/bn/blog'],
]);

// ----- structured data -----

it('tells a search engine who runs the website, on the home page', function (): void {
    SiteFixtures::setting('brand.name_en', 'Dorodi Health');
    SiteFixtures::setting('brand.name_bn', '');
    $logo = SiteFixtures::PUBLIC_URL.'/brand/dorodi-mark-full-colour.svg';

    expect(siteSeoData('/en'))->toBe([
        ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'Dorodi Health', 'url' => SiteFixtures::PUBLIC_URL.'/en', 'logo' => $logo],
        ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => 'Dorodi Health', 'url' => SiteFixtures::PUBLIC_URL.'/en'],
    ])->and(siteSeoData('/bn')[0]['name'])->toBe('Dorodi Health');
});

it('names the logo an admin has uploaded, with its full address', function (): void {
    $logo = app(FileStore::class)->storeGenerated(ObjectPath::brand(), ContentFixtures::png(), 'image/png');
    ContentFixtures::nameLogo($logo->id);

    expect(siteSeoData('/bn')[0]['logo'])->toBe(SiteFixtures::PUBLIC_URL."/brand/logo/{$logo->id}");
});

it('describes a post by its title, its Dhaka day, its picture and the brand, and by nothing else', function (): void {
    $picture = CmsFixtures::liveImage()->id;
    SiteFixtures::imageCopy($picture, 480);
    SiteFixtures::imageCopy($picture, 960);
    // 20:00 UTC on the 12th is the 13th in Dhaka.
    SiteFixturesCms::live('post', 'tips', version: [
        'title' => 'হাঁটার উপকার', 'blocks' => [CmsFixtures::imageBlock($picture)], 'seo' => ['title' => 'Another title for the head', 'description' => null],
    ], at: '2027-01-12 20:00:00+00');
    $post = fn (string $slug, string $headline, string $day, string $image): array => [
        '@context' => 'https://schema.org',
        '@type' => 'BlogPosting',
        'headline' => $headline,
        'datePublished' => $day,
        'image' => SiteFixtures::PUBLIC_URL.$image,
        'url' => SiteFixtures::PUBLIC_URL."/bn/blog/{$slug}",
        'publisher' => ['@type' => 'Organization', 'name' => 'দরদী', 'logo' => SiteFixtures::PUBLIC_URL.'/brand/dorodi-mark-full-colour.svg'],
    ];

    expect(siteSeoData('/bn/blog/tips'))->toBe($post('tips', 'হাঁটার উপকার', '2027-01-13', "/media/{$picture}/960"))
        ->and(siteSeoData('/bn/blog/first-post'))->toBe($post('first-post', 'Title bn 1', '2027-01-15', '/brand/og-default.png'));
});

it('lists the questions of the FAQ page with their answers as plain words', function (): void {
    siteSeoFaq('paying', ['type' => 'faq', 'question' => 'How do I pay?', 'answer' => [
        ['text' => 'With '], ['text' => 'bKash', 'marks' => ['bold']], ['text' => ' or a card. '], ['text' => 'See more', 'href' => 'https://example.com/pay'],
    ]], CmsFixtures::paragraph('Not a question'), SiteFixturesCms::faq('Is it safe?', 'Yes.'));
    siteSeoFaq('calls', SiteFixturesCms::faq('No answer yet', ' '));

    $question = fn (string $name, string $text): array => ['@type' => 'Question', 'name' => $name, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $text]];
    expect(siteSeoData('/bn/faq'))->toBe([
        '@context' => 'https://schema.org',
        '@type' => 'FAQPage',
        'mainEntity' => [$question('How do I pay?', 'With bKash or a card. See more'), $question('Is it safe?', 'Yes.')],
    ]);
});

it('describes a video by its title, its words, its cover, its day and its length', function (int $seconds, string $length): void {
    expect(json_decode(SeoJson::video('হাঁটার উপকার', 'One. Two.', '/media/video-covers/x/960', '2027-01-10', $seconds), true))->toBe([
        '@context' => 'https://schema.org',
        '@type' => 'VideoObject',
        'name' => 'হাঁটার উপকার',
        'description' => 'One. Two.',
        'thumbnailUrl' => SiteFixtures::PUBLIC_URL.'/media/video-covers/x/960',
        'uploadDate' => '2027-01-10',
        'duration' => $length,
    ]);
})->with([[45, 'PT45S'], [180, 'PT3M'], [245, 'PT4M5S'], [3600, 'PT1H'], [3725, 'PT1H2M5S']]);

it('puts that description of a video into the first HTML, with no key the plan does not name and no address to play', function (): void {
    $this->withoutVite();
    $title = 'Walk </script><script>alert(1)</script> & "care"';
    $video = Videos::public(['title' => $title]);
    Videos::cover($video);
    $data = siteSeoData("/bn/videos/{$video->id}");

    expect($data['@type'])->toBe('VideoObject')
        ->and($data['name'])->toBe($title)
        ->and(SiteFixturesSeo::foreignKeys($data))->toBe([])
        ->and(json_encode($data))->not->toContain('media\/videos')
        ->and(siteSeoData('/bn/videos'))->toBeNull();
});

it('sends no FAQ data without a question', function (): void {
    expect(siteSeoData('/bn/faq'))->toBeNull();
    siteSeoFaq('calls', SiteFixturesCms::faq('No answer yet', ''));
    expect(siteSeoData('/bn/faq'))->toBeNull();
});

it('sends structured data on three pages only, with no key the plan does not name', function (): void {
    siteSeoFaq('paying', SiteFixturesCms::faq('How do I pay?'));
    $with = [];
    foreach (siteSeoPages() as $name => [$address]) {
        $data = siteSeoData($address);
        if ($data !== null) {
            $with[] = $name;
            expect(SiteFixturesSeo::foreignKeys($data))->toBe([], $name);
        }
    }

    expect($with)->toBe(['site.home', 'site.faq', 'site.blog.post']);
});

it('has a key check that finds a foreign key at any depth', function (array $more, string $found): void {
    $post = ['@context' => 'https://schema.org', '@type' => 'BlogPosting', 'headline' => 'x', 'publisher' => ['@type' => 'Organization', 'name' => 'x']];

    expect(SiteFixturesSeo::foreignKeys($post))->toBe([])
        ->and(SiteFixturesSeo::foreignKeys(array_replace_recursive($post, $more)))->toContain($found)
        ->and(SiteFixturesSeo::foreignKeys([$post, array_replace_recursive($post, $more)]))->toContain($found);
})->with([
    'an author' => [['author' => ['@type' => 'Person', 'name' => 'x']], 'BlogPosting.author'],
    'a last change' => [['dateModified' => '2027-01-15'], 'BlogPosting.dateModified'],
    'inside the publisher' => [['publisher' => ['telephone' => 'x']], 'Organization.telephone'],
    'a doctor' => [['@type' => 'Physician'], 'Physician'],
]);

it('cannot be closed by a title, and gives it back whole', function (): void {
    $title = 'Heart </script><script>alert(1)</script> & "care" it\'s <!--';
    SiteFixturesCms::live('post', 'crooked', version: ['title' => $title]);
    siteSeoFaq('crooked', SiteFixturesCms::faq($title, $title));
    SiteFixturesSeo::open();

    foreach (['/bn/blog/crooked', '/bn/faq'] as $address) {
        $html = siteSeoHtml($address);
        expect(preg_match('~<script type="application/ld\+json" data-inertia="ld">(.*?)</script>~s', $html, $block))->toBe(1)
            ->and($block[1])->not->toContain('<')->not->toContain('>')->not->toContain('&')->not->toContain("'")
            ->and(json_encode(SiteFixturesSeo::structured($html), JSON_THROW_ON_ERROR))->toContain((string) json_encode($title))
            ->and($html)->not->toContain('<script>alert(1)');
    }
    expect(SiteFixturesSeo::find(siteSeoHtml('/bn/blog/crooked'), '//title')[0]->textContent)->toStartWith($title);
});

it('writes Bangla as letters, not as codes three times as long', function (): void {
    expect(SeoJson::encode(['name' => 'দরদী']))->toBe('{"name":"দরদী"}');
});

// ----- the host -----

it('puts no part of a forged request into a head', function (string $address): void {
    siteSeoFaq('paying', SiteFixturesCms::faq('How do I pay?'));
    SiteFixturesSeo::open();
    config(['trustedproxy.proxies' => ['127.0.0.1']]);

    $html = (string) $this->withHeaders(['X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'http', 'X-Forwarded-Prefix' => '/evil', 'Referer' => 'https://evil.example/x'])
        ->get("http://evil.example{$address}?next=https://evil.example")->assertOk()->getContent();
    $head = substr($html, 0, (int) strpos($html, '</head>'));

    expect($head)->toContain(SiteFixtures::PUBLIC_URL)->not->toContain('evil');
})->with(siteSeoPages());
