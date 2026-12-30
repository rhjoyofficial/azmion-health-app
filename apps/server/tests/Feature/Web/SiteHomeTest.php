<?php

declare(strict_types=1);

use App\Core\Directory\DoctorNow;
use App\Core\Directory\EmptyDoctorDirectory;
use App\Core\Directory\PublicDoctorDirectory;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * The home page (WB-01, plan-WP-10 decision 18, lead decisions G1 to G4 and K6): every section comes from data and is null
 * or empty when there is none, with no reason sent.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** @return array{type: string, ordered: bool, items: list<list<array<string, mixed>>>} */
function siteHomeList(string ...$items): array
{
    return ['type' => 'list', 'ordered' => true, 'items' => array_map(fn (string $item): array => [['text' => $item]], $items)];
}

it('stands with nothing in the CMS and no doctor: every section is absent, the buttons and the two apps stay', function (): void {
    app()->instance(PublicDoctorDirectory::class, new EmptyDoctorDirectory);
    $props = SiteFixturesCms::props('/bn');

    expect(array_diff_key($props, array_flip(['site', 'seo', 'errors', 'brand', 'prefs', 'auth', 'sampleMode'])))->toBe([
        'hero' => null,
        'actions' => ['findDoctor' => '/bn/doctors', 'seeDoctorNow' => null],
        'howItWorks' => null,
        'services' => null,
        'doctors' => [],
        'perks' => null,
        'questions' => null,
        'videosHref' => null,
        'apps' => ['android' => null, 'ios' => null],
        'posts' => null,
    ])->and($props['seo']['title'])->not->toBe('')
        ->and($props['seo']['canonical'])->toBe(SiteFixtures::PUBLIC_URL.'/bn')
        ->and(array_column($props['seo']['alternates'], 'locale'))->toBe(['bn', 'en']);
});

it('takes the hero from the page home: headline, sub-line, the first picture with its alt text', function (): void {
    $picture = CmsFixtures::liveImage()->id;
    SiteFixtures::imageCopy($picture, 960);
    SiteFixtures::imageCopy($picture, 480);
    SiteFixturesCms::live('page', 'home', version: [
        'title' => 'See a doctor', 'summary' => 'From home', 'seo' => ['title' => 'Head title', 'description' => 'Head words'],
        'blocks' => [CmsFixtures::paragraph('Not shown here.'), CmsFixtures::imageBlock($picture, 'A doctor', 'A caption')],
    ]);

    $props = SiteFixturesCms::props('/bn');

    expect($props['hero'])->toBe(['headline' => 'See a doctor', 'subline' => 'From home', 'picture' => [
        'url' => "/media/{$picture}/960",
        'copies' => [['url' => "/media/{$picture}/480", 'width' => 480], ['url' => "/media/{$picture}/960", 'width' => 960]],
        'alt' => 'A doctor',
    ]])->and($props['seo']['title'])->toBe('Head title')
        ->and($props['seo']['description'])->toBe('Head words')
        ->and($props['seo']['ogImage'])->toBe(SiteFixtures::PUBLIC_URL."/media/{$picture}/960")
        ->and(json_encode($props))->not->toContain('Not shown here')->not->toContain('A caption');
});

it('shows the hero without a photo when the picture was taken back or is too large for low data', function (): void {
    $picture = CmsFixtures::liveImage()->id;
    SiteFixtures::imageCopy($picture, 480, 200 * 1024);
    SiteFixturesCms::live('page', 'home', version: ['title' => 'Hello', 'blocks' => [CmsFixtures::imageBlock($picture)]]);

    expect(SiteFixturesCms::props('/bn', SiteFixturesCms::lowData())['hero']['picture'])->toBeNull();

    DB::table('files')->where('id', $picture)->update(['deleted_at' => SiteFixturesCms::ago('1 minute')]);
    $props = SiteFixturesCms::props('/bn', ['dorodi_low_data' => '0']);
    expect($props['hero']['picture'])->toBeNull()
        ->and($props['hero']['headline'])->toBe('Hello')
        ->and($props['seo']['ogImage'])->toBe(SiteFixtures::PUBLIC_URL.'/brand/og-default.png');
});

it('shows up to three steps of the first list of how-it-works, as plain words', function (): void {
    SiteFixturesCms::live('page', 'how-it-works', version: ['blocks' => [
        CmsFixtures::paragraph(),
        ['type' => 'list', 'ordered' => true, 'items' => [[['text' => 'Choose '], ['text' => 'a doctor', 'marks' => ['bold'], 'href' => '/bn/doctors']], [['text' => 'Pick a time']], [['text' => 'Talk']], [['text' => 'Fourth']]]],
        siteHomeList('Another list'),
    ]]);

    expect(SiteFixturesCms::props('/bn')['howItWorks'])->toBe(['steps' => ['Choose a doctor', 'Pick a time', 'Talk'], 'href' => '/bn/how-it-works']);
});

it('leaves how it works out when the page has no list', function (): void {
    SiteFixturesCms::live('page', 'how-it-works');

    expect(SiteFixturesCms::props('/bn')['howItWorks'])->toBeNull();
});

it('shows the first services, questions and posts, as many as the settings say', function (): void {
    foreach (['a' => 3, 'b' => 1, 'c' => 2] as $slug => $sort) {
        SiteFixturesCms::live('service', "service-{$slug}", entry: ['sort' => $sort], version: ['title' => "Service {$slug}", 'summary' => $slug === 'b' ? null : 'Words']);
        SiteFixturesCms::live('post', "post-{$slug}", at: "2027-01-1{$sort} 20:00:00+00");
    }
    SiteFixturesCms::live('faq', 'no-question', entry: ['sort' => 1]);
    SiteFixturesCms::live('faq', 'first', entry: ['sort' => 2], version: ['blocks' => [
        CmsFixtures::paragraph(), SiteFixturesCms::faq('One?'), SiteFixturesCms::faq('Two?'), SiteFixturesCms::faq('Three?'),
    ]]);
    SiteFixturesCms::live('faq', 'second', entry: ['sort' => 3], version: ['blocks' => [SiteFixturesCms::faq('Other topic?')]]);
    foreach (['site.home_services', 'site.home_questions', 'site.home_posts'] as $key) {
        SiteFixtures::setting($key, 2);
    }

    $props = SiteFixturesCms::props('/bn');

    expect($props['services'])->toBe(['items' => [
        ['title' => 'Service b', 'summary' => null, 'href' => '/bn/services#service-b'],
        ['title' => 'Service c', 'summary' => 'Words', 'href' => '/bn/services#service-c'],
    ], 'href' => '/bn/services'])
        ->and($props['questions'])->toBe(['items' => [
            ['question' => 'One?', 'answer' => [['text' => 'An answer.']]], ['question' => 'Two?', 'answer' => [['text' => 'An answer.']]],
        ], 'href' => '/bn/faq'])
        ->and(array_column($props['posts']['items'], 'href'))->toBe(['/bn/blog/post-a', '/bn/blog/post-c'])
        // 20:00 UTC on the 13th is the 14th in Dhaka.
        ->and($props['posts']['items'][0])->toBe(['title' => 'Title bn 1', 'summary' => 'Sample summary', 'href' => '/bn/blog/post-a', 'publishedOn' => '2027-01-14', 'picture' => null])
        ->and($props['posts']['href'])->toBe('/bn/blog');
});

it('hides a section whose count is 0 and asks nothing for it', function (): void {
    SiteFixturesCms::live('service', 'video');
    SiteFixturesCms::live('faq', 'questions', version: ['blocks' => [SiteFixturesCms::faq('Why?')]]);
    SiteFixturesCms::live('post', 'tips');
    $directory = SiteFixtures::siteFakeDoctors(2);
    $before = count(SiteFixturesCms::pageReads('/bn'));
    foreach (['site.home_services', 'site.home_questions', 'site.home_posts', 'site.home_doctors'] as $key) {
        SiteFixtures::setting($key, 0);
    }
    $asked = count($directory->received);

    $reads = SiteFixturesCms::pageReads('/bn');
    $props = SiteFixturesCms::props('/bn');

    expect([$props['services'], $props['questions'], $props['posts'], $props['doctors']])->toBe([null, null, null, []])
        ->and(count($reads))->toBe($before - 3)
        ->and(count($directory->received))->toBe($asked);
});

it('shows the first doctors of the contract, asked with no filter, each with the page of this language', function (): void {
    SiteFixtures::setting('site.home_doctors', 2);
    $directory = SiteFixtures::siteFakeDoctors(3);

    $doctors = SiteFixturesCms::props('/en')['doctors'];

    expect($doctors)->toHaveCount(2)
        ->and(array_column($doctors, 'href'))->toBe(['/en/doctors/'.SiteFixtures::doctorId(1), '/en/doctors/'.SiteFixtures::doctorId(2)])
        ->and(array_keys($doctors[0]))->toBe(['doctor', 'href'])
        ->and($doctors[0]['doctor']['name'])->toBe('Test Doctor')
        ->and($doctors[0]['doctor'])->not->toHaveKey('sex')
        ->and($directory->received)->toHaveCount(1)
        ->and($directory->received[0]->isEmpty())->toBeTrue();
});

it('shows the perks only while their page is live', function (): void {
    SiteFixturesCms::live('page', 'perks', version: ['title' => 'Perks', 'summary' => 'For members']);

    expect(SiteFixturesCms::props('/bn')['perks'])->toBe(['title' => 'Perks', 'summary' => 'For members', 'href' => '/bn/perks'])
        ->and(SiteFixturesCms::props('/en')['perks'])->toBeNull();
});

it('takes no text of another kind that has the same word', function (): void {
    foreach (['home', 'perks', 'how-it-works'] as $slug) {
        SiteFixturesCms::live('service', $slug, version: ['title' => 'A service', 'blocks' => [siteHomeList('x')]]);
    }
    $props = SiteFixturesCms::props('/bn');

    expect([$props['hero'], $props['perks'], $props['howItWorks']])->toBe([null, null, null]);
});

it('links a store only for an address the rule accepts, and never says why one is missing', function (): void {
    SiteFixtures::setting('apps.android_store_url', 'https://play.google.com/store/apps/details?id=com.azmion.dorodi');
    SiteFixtures::setting('apps.ios_store_url', 'https://apps.apple.com.evil.example/app/id123456789');

    expect(SiteFixturesCms::props('/bn')['apps'])->toBe(['android' => 'https://play.google.com/store/apps/details?id=com.azmion.dorodi', 'ios' => null]);
});

it('offers "see a doctor now" only while it is sold (lead decision K6; DoctorNowOfferTest)', function (): void {
    expect(SiteFixturesCms::props('/bn')['actions']['seeDoctorNow'])->toBeNull();

    app()->instance(DoctorNow::class, new class implements DoctorNow
    {
        public function isOffered(): bool
        {
            return true;
        }
    });

    expect(SiteFixturesCms::props('/bn')['actions']['seeDoctorNow'])->toBe('/app/instant');
});

it('shows the card of the health videos while its language has a public one, and leads where the menu leads', function (): void {
    $card = fn (string $locale): array => [
        SiteFixturesCms::props("/{$locale}")['videosHref'],
        array_column(SiteFixturesCms::props("/{$locale}")['site']['menu'], 'href', 'labelKey')['nav.patient.videos'] ?? null,
    ];
    $video = Videos::public();
    expect($card('bn'))->toBe(['/bn/videos', '/bn/videos'])
        ->and($card('en'))->toBe([null, null]);

    Videos::makePrivate($video);
    expect($card('bn'))->toBe([null, null]);
});

it('reads at most ten times for a full page, the pictures of all sections in one (decision 35)', function (): void {
    Videos::public();
    SiteFixtures::siteFakeDoctors(4);
    SiteFixturesCms::live('page', 'home', version: ['blocks' => [CmsFixtures::imageBlock(CmsFixtures::liveImage()->id)]]);
    SiteFixturesCms::live('page', 'how-it-works', version: ['blocks' => [siteHomeList('One')]]);
    SiteFixturesCms::live('page', 'perks');
    for ($number = 1; $number <= 4; $number++) {
        SiteFixturesCms::live('service', "service-{$number}");
        SiteFixturesCms::live('faq', "faq-{$number}", version: ['blocks' => [SiteFixturesCms::faq('Why?')]]);
        SiteFixturesCms::live('post', "post-{$number}", version: ['blocks' => [CmsFixtures::imageBlock(CmsFixtures::liveImage()->id)]]);
    }

    $props = SiteFixturesCms::props('/bn');
    expect($props['posts']['items'][0]['picture'])->not->toBeNull()
        ->and(array_filter($props, fn (mixed $value): bool => $value === null))->toBe([])
        ->and(count(SiteFixturesCms::pageReads('/bn')))->toBe(10);
});
