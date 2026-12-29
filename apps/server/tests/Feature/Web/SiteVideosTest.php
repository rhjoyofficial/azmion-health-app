<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Web\Support\SiteLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\FactorsFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * The two pages of the public health videos (plan-WP-10 decisions 24 and 24a, lead decisions T1 to T3): GET
 * /{locale}/videos and GET /{locale}/videos/{video}. Which video is public is PublicVideosTest; here it is what the pages
 * send, what they refuse, and that no address of a file stands in a page nobody pressed play on.
 */

beforeEach(function (): void {
    $this->clock = Videos::boot();
    // What the server sends is asked here, not which script files a build made.
    $this->withoutVite();
});

const SITE_VIDEO_SHARED = ['errors', 'brand', 'prefs', 'auth', 'sampleMode'];

function siteVideosOpen(): void
{
    SiteFixtures::setting('system.sample_mode', false);
    SiteFixtures::setting('site.indexing_enabled', true);
}

/** @return list<string> the titles of a list page */
function siteVideoTitles(string $address, bool $lowData = false): array
{
    return array_column(Videos::props($address, $lowData)['videos'], 'title');
}

/** Public Bangla videos "Sample: 1" (oldest) to "Sample: $count", one a day. */
function siteVideosMake(int $count, array $over = []): void
{
    for ($number = 1; $number <= $count; $number++) {
        Videos::public(['title' => "Sample: {$number}", 'published_at' => sprintf('2027-01-%02d 05:00:00+00', $number), ...$over]);
    }
}

/** @return list<string> */
function siteVideoReads(string $address): array
{
    return array_values(array_filter(
        SiteFixtures::queries(fn () => test()->get($address)->assertOk()),
        fn (string $sql): bool => preg_match('/\b(files|health_\w+|cms_\w+)\b/', $sql) === 1,
    ));
}

// ----- the list -----

it('sends a list with exactly what its cards show', function (): void {
    $topic = Videos::topic('heart');
    $video = Videos::public(['topic_id' => $topic->id, 'title' => 'Sample: a title', 'duration_seconds' => 245, 'published_at' => '2027-01-09 20:30:00+00']);
    Videos::cover($video);

    $props = Videos::props('/bn/videos');

    expect(array_keys(array_diff_key($props, array_flip(SITE_VIDEO_SHARED))))->toEqualCanonicalizing([
        'site', 'seo', 'videos', 'topics', 'filters', 'listHref', 'olderCursor', 'laterPage', 'otherLanguageHref', 'blogHref', 'signedInHref', 'healthNote', 'empty',
    ])->and($props['videos'])->toBe([[
        'title' => 'Sample: a title', 'href' => "/bn/videos/{$video->id}", 'seconds' => 245, 'publishedOn' => '2027-01-10',
        'publisher' => ['name' => 'দরদী', 'bmdcNumber' => null], 'topic' => 'বিষয় heart',
        'picture' => ['url' => "/media/video-covers/{$video->id}/960", 'copies' => [
            ['url' => "/media/video-covers/{$video->id}/480", 'width' => 480], ['url' => "/media/video-covers/{$video->id}/960", 'width' => 960],
        ]],
    ]])->and($props['topics'])->toBe([['key' => 'heart', 'name' => 'বিষয় heart']])
        ->and($props['filters'])->toBe(['q' => null, 'topic' => null])
        ->and([$props['listHref'], $props['olderCursor'], $props['laterPage'], $props['empty']])->toBe(['/bn/videos', null, false, false])
        ->and([$props['otherLanguageHref'], $props['blogHref'], $props['signedInHref']])->toBe([null, '/bn/blog', null])
        ->and($props['healthNote'])->toBe('এটি সাধারণ স্বাস্থ্য তথ্য, ব্যক্তিগত চিকিৎসা পরামর্শ নয়।');
});

it('sends no id of a file or topic, no moment, no status, nobody\'s name', function (): void {
    $topic = Videos::topic('heart');
    $video = Videos::public(['topic_id' => $topic->id, 'published_at' => '2027-01-09 20:30:00+00', 'description' => 'Words.']);
    $cover = Videos::cover($video);
    $staff = DB::table('users')->where('id', $video->uploaded_by)->first();
    $body = (string) $this->get('/bn/videos')->getContent().(string) $this->get("/bn/videos/{$video->id}")->getContent();

    foreach ([$topic->id, $cover, $video->source_file_id, $video->uploaded_by, Videos::fileIdOf($video), Videos::fileIdOf($video, 'low_data'),
        '20:30', 'is_public', 'published_at', 'play_count', 'uploaded_by', '/media/videos/', 'signature', ...array_filter([$staff->email ?? null])] as $secret) {
        expect($body)->not->toContain($secret);
    }
});

it('leads page after page to the older videos and back to the newest', function (): void {
    SiteFixtures::setting('site.videos_per_page', 3);
    siteVideosMake(7);

    $first = Videos::props('/bn/videos');
    $second = Videos::props('/bn/videos?cursor='.$first['olderCursor']);
    $third = Videos::props('/bn/videos?cursor='.$second['olderCursor']);

    expect(array_column($first['videos'], 'title'))->toBe(['Sample: 7', 'Sample: 6', 'Sample: 5'])
        ->and(array_column($second['videos'], 'title'))->toBe(['Sample: 4', 'Sample: 3', 'Sample: 2'])
        ->and(array_column($third['videos'], 'title'))->toBe(['Sample: 1'])
        // The cursor is the public address word of the last video and nothing else (T1).
        ->and($first['videos'][2]['href'])->toBe('/bn/videos/'.$first['olderCursor'])
        ->and([$first['laterPage'], $second['laterPage'], $third['laterPage']])->toBe([false, true, true])
        ->and($third['olderCursor'])->toBeNull();
});

it('shows 12 videos, and fewer in low data, never more than normally', function (int $normal, int $low, int $shown): void {
    siteVideosMake(13);
    expect(siteVideoTitles('/bn/videos'))->toHaveCount(12);

    SiteFixtures::setting('site.videos_per_page', $normal);
    SiteFixtures::setting('low_data.page_size', $low);

    expect(siteVideoTitles('/bn/videos', lowData: true))->toHaveCount($shown);
})->with([[10, 5, 5], [3, 5, 3]]);

it('takes the smallest copy in low data, and no picture when even that is too heavy', function (): void {
    $video = Videos::public();
    Videos::cover($video, [480 => 20 * 1024, 960 => 60 * 1024]);
    $picture = fn (): ?array => Videos::props('/bn/videos', lowData: true)['videos'][0]['picture'];

    expect($picture())->toBe(['url' => "/media/video-covers/{$video->id}/480", 'copies' => []]);

    SiteFixtures::setting('low_data.image_max_kb', 20);
    expect($picture())->not->toBeNull();
    DB::table('files')->where('object_key', 'like', '%/w480')->update(['size_bytes' => 20 * 1024 + 1]);
    expect($picture())->toBeNull()
        ->and(Videos::props("/bn/videos/{$video->id}", lowData: true)['picture'])->toBeNull();
});

it('narrows to a topic of the buttons, and is the common 404 for any other', function (string $query, ?array $titles): void {
    Videos::public(['topic_id' => Videos::topic('heart')->id, 'title' => 'Sample: heart']);
    Videos::public(['topic_id' => Videos::topic('switched_off', active: false)->id, 'title' => 'Sample: off']);
    Videos::published(['topic_id' => Videos::topic('only_private')->id]);
    Videos::public(['topic_id' => Videos::topic('only_english')->id, 'language' => 'en']);
    Videos::topic('unused');

    $answer = $this->get("/bn/videos?{$query}");

    if ($titles === null) {
        expect(SiteFixtures::withoutUrl($answer->assertNotFound()))->toBe(SiteFixtures::withoutUrl($this->get('/bn/unknown-slug')));
    } else {
        $props = SiteFixtures::page($answer->assertOk())['props'];
        expect(array_column($props['videos'], 'title'))->toBe($titles)->and($props['filters']['topic'])->toBe('heart');
    }
})->with([
    'good' => ['topic=heart', ['Sample: heart']],
    'good, with a search' => ['topic=heart&q=heart', ['Sample: heart']],
    'good, a search that finds nothing' => ['topic=heart&q=nothing', []],
    'switched off' => ['topic=switched_off', null],
    'only a private video' => ['topic=only_private', null],
    'only in the other language' => ['topic=only_english', null],
    'without a video' => ['topic=unused', null],
    'unknown' => ['topic=unknown', null],
    'malformed' => ['topic=HEART%00', null],
    'a list' => ['topic[]=heart', null],
    'too long' => ['topic='.str_repeat('a', 300), null],
    'bytes that are no text' => ['topic=%FF%FE', null],
    'bad beside a bad search' => ['topic=unknown&q=x', null],
]);

it('opens the plain list for an empty topic', function (): void {
    siteVideosMake(1);

    expect(siteVideoTitles('/bn/videos?topic='))->toBe(['Sample: 1']);
});

it('finds a title by the words in it, taken as they are', function (string $q, array $titles): void {
    foreach (['Sample: 100% fruit', 'Sample: a_b', 'Sample: aXb'] as $title) {
        Videos::public(['title' => $title]);
    }

    $props = Videos::props('/bn/videos?q='.rawurlencode($q));

    expect(array_column($props['videos'], 'title'))->toBe($titles)
        ->and($props['filters']['q'])->toBe(trim($q))
        ->and($props['empty'])->toBeFalse();
})->with([
    'per cent' => ['0%', ['Sample: 100% fruit']],
    'underscore' => ['a_b', ['Sample: a_b']],
    'spaces around' => ['  fruit ', ['Sample: 100% fruit']],
    'nothing' => ['zebra', []],
]);

it('sends a bad search or cursor on, once, to the list with what passed', function (string $query, string $to): void {
    siteVideosMake(3, ['topic_id' => Videos::topic('heart')->id]);
    $gone = Videos::public();
    Videos::makePrivate($gone);
    $good = (string) DB::table('health_videos')->where('title', 'Sample: 2')->value('id');
    $query = strtr($query, ['{gone}' => $gone->id, '{good}' => $good]);

    $load = $this->get("/bn/videos?{$query}", ['Referer' => 'https://evil.example/x']);
    $visit = $this->get("/bn/videos?{$query}", SiteFixtures::visit());

    foreach ([$load, $visit] as $answer) {
        expect($answer->getStatusCode())->toBe(302)
            ->and($answer->headers->get('Location'))->toBe(SiteFixtures::PUBLIC_URL.$to);
    }
    $this->get($to)->assertOk();
})->with([
    'one character' => ['q=x', '/bn/videos'],
    '61 characters' => ['q='.str_repeat('a', 61), '/bn/videos'],
    'a control character' => ['q=ab%00cd', '/bn/videos'],
    'a search as a list' => ['q[]=heart', '/bn/videos'],
    'bytes that are no text' => ['q=%FF%FE%FF', '/bn/videos'],
    'a cursor that is no id' => ['cursor=abc', '/bn/videos'],
    'a cursor as a list' => ['cursor[]=x', '/bn/videos'],
    'a cursor of a video that went private' => ['cursor={gone}', '/bn/videos'],
    'a cursor of no video' => ['cursor=0193b6f2-7c1a-7000-8000-00000000ffff', '/bn/videos'],
    'a good topic stays' => ['topic=heart&q=x', '/bn/videos?topic=heart'],
    'a good search stays' => ['q=Sample&cursor=abc', '/bn/videos?q=Sample'],
    'a cursor goes with a refused search' => ['q=x&cursor={good}', '/bn/videos'],
    'what the list does not know goes' => ['topic=heart&cursor=abc&utm_source=x', '/bn/videos?topic=heart'],
]);

it('counts a search as a page view, never on the limit of the doctor search', function (): void {
    SiteFixtures::setting('rate_limits.site_search', [1, 1]);
    siteVideosMake(1);

    for ($i = 0; $i < 3; $i++) {
        $this->get('/bn/videos?q=Sample')->assertOk()->assertHeader('X-RateLimit-Limit', '300');
    }
    $this->get('/bn/doctors?q=heart')->assertStatus(200);
});

// ----- no video -----

it('says honestly that there is none yet in this language, and leads on', function (bool $english): void {
    $private = Videos::published(['title' => 'Sample: secret words']);
    if ($english) {
        Videos::public(['language' => 'en', 'title' => 'Sample: English words']);
    }

    $answer = $this->get('/bn/videos')->assertOk();
    $props = SiteFixtures::page($answer)['props'];

    expect($props['empty'])->toBeTrue()
        ->and([$props['videos'], $props['topics'], $props['olderCursor']])->toBe([[], [], null])
        ->and($props['otherLanguageHref'])->toBe($english ? '/en/videos' : null)
        ->and($props['site']['languageHrefs']['en'])->toBe($english ? '/en/videos' : '/en')
        ->and($props['blogHref'])->toBe('/bn/blog')
        ->and($answer->getContent())->not->toContain('secret words')->not->toContain('English words')->not->toContain($private->id);
})->with(['nowhere' => false, 'only in the other language' => true]);

it('is a 404 on both pages while videos are switched off, the same as any unknown page', function (): void {
    $video = Videos::public();
    SiteFixtures::setting('videos.enabled', false);
    $unknown = SiteFixtures::withoutUrl($this->get('/bn/unknown-slug'));

    foreach (['/bn/videos', "/bn/videos/{$video->id}", '/bn/videos?topic=x&q=y', '/bn/videos?q=x'] as $address) {
        expect(SiteFixtures::withoutUrl($this->get($address)->assertNotFound()))->toBe($unknown);
    }
});

// ----- one video -----

it('sends a video with exactly what its page shows', function (): void {
    $heart = Videos::topic('heart');
    $video = Videos::public([
        'topic_id' => $heart->id, 'title' => 'Sample: a title', 'description' => "One.\nTwo.", 'duration_seconds' => 185, 'published_at' => '2027-01-09 20:30:00+00',
    ]);
    Videos::cover($video);
    $other = Videos::public(['title' => 'Sample: another']);

    $props = Videos::props("/bn/videos/{$video->id}");

    expect(array_keys(array_diff_key($props, array_flip(SITE_VIDEO_SHARED))))->toEqualCanonicalizing([
        'site', 'seo', 'title', 'publisher', 'topic', 'publishedOn', 'seconds', 'healthNote', 'description', 'picture', 'bytes', 'more', 'listHref',
    ])->and([$props['title'], $props['seconds'], $props['publishedOn'], $props['description']])->toBe(['Sample: a title', 185, '2027-01-10', "One.\nTwo."])
        ->and($props['publisher'])->toBe(['name' => 'দরদী', 'bmdcNumber' => null])
        ->and($props['topic'])->toBe(['name' => 'বিষয় heart', 'href' => '/bn/videos?topic=heart'])
        ->and($props['bytes'])->toBe(['standard' => 56_000_000, 'lowData' => 7_000_000])
        ->and($props['picture']['url'])->toBe("/media/video-covers/{$video->id}/960")
        ->and($props['healthNote'])->toBe('এটি সাধারণ স্বাস্থ্য তথ্য, ব্যক্তিগত চিকিৎসা পরামর্শ নয়।')
        ->and($props['listHref'])->toBe('/bn/videos')
        ->and($props['more'])->toHaveCount(1)
        ->and(array_keys($props['more'][0]))->toBe(['title', 'href', 'seconds', 'publishedOn', 'publisher', 'topic', 'picture'])
        ->and($props['more'][0]['href'])->toBe("/bn/videos/{$other->id}");
});

it('takes the health note from its setting in the language of the page', function (): void {
    $video = Videos::public(['language' => 'en']);
    SiteFixtures::setting('videos.disclaimer_text', ['bn' => 'বাংলা কথা', 'en' => 'English words']);

    expect(Videos::props("/en/videos/{$video->id}")['healthNote'])->toBe('English words')
        ->and(Videos::props('/en/videos')['healthNote'])->toBe('English words')
        ->and(Videos::props('/bn/videos')['healthNote'])->toBe('বাংলা কথা');
});

it('shows as many more videos as the setting says, and none at 0', function (): void {
    $video = Videos::public();
    siteVideosMake(10);

    expect(Videos::props("/bn/videos/{$video->id}")['more'])->toHaveCount(8);
    SiteFixtures::setting('site.video_more_count', 0);
    expect(Videos::props("/bn/videos/{$video->id}")['more'])->toBe([]);
});

it('answers every "no" with the common 404, byte for byte', function (Closure $address): void {
    // The video first: both pages then have the same menu, which names the videos while one is public.
    $path = $address();
    $unknown = $this->get('/bn/unknown-slug')->assertNotFound();
    $answer = $this->get($path)->assertNotFound();

    expect(SiteFixtures::withoutUrl($answer))->toBe(SiteFixtures::withoutUrl($unknown));
})->with([
    'private' => [fn (): string => '/bn/videos/'.Videos::published()->id],
    'a draft' => [fn (): string => '/bn/videos/'.Videos::draft()->id],
    'taken off' => [function (): string {
        $video = Videos::public();
        Videos::takeOff($video);

        return "/bn/videos/{$video->id}";
    }],
    'under the other language' => [fn (): string => '/bn/videos/'.Videos::public(['language' => 'en'])->id],
    'unknown' => [fn (): string => '/bn/videos/0193b6f2-7c1a-7000-8000-00000000ffff'],
    'no id' => [fn (): string => '/bn/videos/first-video'],
    'deeper' => [fn (): string => '/bn/videos/'.Videos::public()->id.'/x'],
]);

it('leads the language switch of a video to the other list when that has one, else to its home', function (bool $english): void {
    $video = Videos::public();
    if ($english) {
        Videos::public(['language' => 'en']);
    }

    $props = Videos::props("/bn/videos/{$video->id}");

    expect($props['site']['languageHrefs'])->toBe(['bn' => "/bn/videos/{$video->id}", 'en' => $english ? '/en/videos' : '/en'])
        ->and($props['seo']['alternates'])->toBe([]);
})->with(['with a list' => true, 'without' => false]);

it('prints a title and a description of markup as text', function (): void {
    $video = Videos::public(['title' => '<script>alert(1)</script>', 'description' => '</script><img src=x onerror=alert(2)>']);

    foreach (['/bn/videos', "/bn/videos/{$video->id}"] as $address) {
        siteVideosOpen();
        $body = (string) $this->get($address)->assertOk()->getContent();
        expect($body)->not->toContain('<script>alert(1)')->not->toContain('</script><img')->not->toContain('<img src=x');
    }
});

// ----- play -----

it('gives the two signed addresses to a press only, never in a page', function (): void {
    $video = Videos::public(['duration_seconds' => 180]);
    $address = "/bn/videos/{$video->id}";
    expect(Videos::props($address))->not->toHaveKey('play')
        ->and($this->get($address, SiteFixtures::visit())->assertOk()->json('props'))->not->toHaveKey('play');

    $press = Videos::press($address)->assertOk();
    $props = $press->json('props');

    expect(array_keys($props['play']))->toBe(['standard', 'lowData', 'expiresAt'])
        ->and($props['play']['standard'])->toStartWith('/media/videos/'.Videos::fileIdOf($video).'?')
        ->and($props['play']['lowData'])->toStartWith('/media/videos/'.Videos::fileIdOf($video, 'low_data').'?')
        // 5 minutes and the length of the video.
        ->and($props['play']['expiresAt'])->toBe('2027-01-15T06:08:00Z')
        ->and($props['play']['standard'])->toContain('expires='.$this->clock->now()->addSeconds(480)->getTimestamp())
        ->and($props)->not->toHaveKey('more')
        ->and((string) $press->headers->get('Cache-Control'))->toContain('private')
        ->and(DB::table('health_video_events')->count())->toBe(0);
});

it('gives no address for a video that may not show', function (): void {
    $video = Videos::public();
    Videos::makePrivate($video);

    expect((string) Videos::press("/bn/videos/{$video->id}")->assertNotFound()->getContent())->not->toContain('signature');
});

it('is the same page at two loads, so the browser keeps it', function (string $page): void {
    $video = Videos::public();
    $address = strtr($page, ['{video}' => $video->id]);
    $tag = (string) $this->get($address)->assertOk()->headers->get('ETag');
    $this->clock->advance('10 minutes');

    expect($tag)->not->toBe('');
    $this->get($address, ['If-None-Match' => $tag])->assertStatus(304);
})->with(['/bn/videos', '/bn/videos/{video}']);

// ----- the head -----

it('describes a video in the head, with its cover', function (): void {
    siteVideosOpen();
    $video = Videos::public([
        'title' => 'Sample: a title', 'description' => "One <b>line</b>.\nTwo.", 'duration_seconds' => 3725, 'published_at' => '2027-01-09 20:30:00+00',
    ]);
    Videos::cover($video);

    $seo = Videos::props("/bn/videos/{$video->id}")['seo'];
    $data = json_decode((string) $seo['structuredData'], true, flags: JSON_THROW_ON_ERROR);

    expect($seo['title'])->toBe('Sample: a title')
        ->and($seo['description'])->toBe('One <b>line</b>. Two.')
        ->and($seo['canonical'])->toBe(SiteFixtures::PUBLIC_URL."/bn/videos/{$video->id}")
        ->and($seo['robots'])->toBe('index, follow')
        ->and($seo['ogType'])->toBe('video.other')
        ->and($seo['ogImage'])->toBe(SiteFixtures::PUBLIC_URL."/media/video-covers/{$video->id}/960")
        // Never the address of the file: it dies after minutes.
        ->and($data)->toBe([
            '@context' => 'https://schema.org', '@type' => 'VideoObject', 'name' => 'Sample: a title', 'description' => 'One <b>line</b>. Two.',
            'thumbnailUrl' => SiteFixtures::PUBLIC_URL."/media/video-covers/{$video->id}/960", 'uploadDate' => '2027-01-10', 'duration' => 'PT1H2M5S',
        ])
        ->and($seo['structuredData'])->not->toContain('<');
});

it('gives a video without a cover no structured data and the default picture', function (): void {
    siteVideosOpen();
    $video = Videos::public();

    $seo = Videos::props("/bn/videos/{$video->id}")['seo'];

    // A VideoObject without a picture is refused by every reader of it.
    expect($seo['structuredData'])->toBeNull()
        ->and($seo['ogImage'])->toBe(SiteFixtures::PUBLIC_URL.'/brand/og-default.png')
        ->and($seo['description'])->toBe($video->title);
});

it('shortens a long description for the head', function (): void {
    $video = Videos::public(['description' => str_repeat('word ', 200)]);

    expect(mb_strlen(Videos::props("/bn/videos/{$video->id}")['seo']['description']))->toBeLessThanOrEqual(163);
});

it('says nothing to search engines while the website is closed to them', function (): void {
    $video = Videos::public();
    Videos::cover($video);

    foreach (['/bn/videos', "/bn/videos/{$video->id}"] as $address) {
        $seo = Videos::props($address)['seo'];
        expect([$seo['robots'], $seo['structuredData']])->toBe(['noindex, nofollow', null]);
    }
});

it('gives a list of one topic an address of its own, and keeps every other list out', function (string $query, string $robots, string $canonical): void {
    siteVideosOpen();
    SiteFixtures::setting('site.videos_per_page', 3);
    siteVideosMake(4, ['topic_id' => Videos::topic('heart')->id]);
    $cursor = Videos::props('/bn/videos')['olderCursor'];

    $seo = Videos::props('/bn/videos'.strtr($query, ['{cursor}' => $cursor]))['seo'];

    expect([$seo['robots'], $seo['canonical'], $seo['alternates'], $seo['ogType']])
        ->toBe([$robots, SiteFixtures::PUBLIC_URL.$canonical, [], 'website'])
        ->and(json_encode($seo))->not->toContain('Sample');
})->with([
    'the list' => ['', 'index, follow', '/bn/videos'],
    'a topic' => ['?topic=heart', 'index, follow', '/bn/videos?topic=heart'],
    'a search' => ['?q=Sample', 'noindex, follow', '/bn/videos'],
    'a topic and a search' => ['?topic=heart&q=Sample', 'noindex, follow', '/bn/videos?topic=heart'],
    'a later page' => ['?cursor={cursor}', 'noindex, follow', '/bn/videos'],
    'anything else' => ['?utm_source=x', 'noindex, follow', '/bn/videos'],
    'an empty topic' => ['?topic=', 'noindex, follow', '/bn/videos'],
]);

it('names the list of the other language as its twin when both have videos, and keeps an empty list out', function (): void {
    siteVideosOpen();
    Videos::public();
    expect(Videos::props('/en/videos')['seo'])->robots->toBe('noindex, follow')->alternates->toBe([]);

    Videos::public(['language' => 'en']);
    expect(Videos::props('/bn/videos')['seo']['alternates'])->toBe([
        ['locale' => 'bn', 'href' => SiteFixtures::PUBLIC_URL.'/bn/videos'], ['locale' => 'en', 'href' => SiteFixtures::PUBLIC_URL.'/en/videos'],
    ]);
});

// ----- the rest -----

it('tells a visitor where a signed-in patient sees all videos once that page exists', function (): void {
    siteVideosMake(1);
    Route::get('/app/videos', fn (): string => '')->name(SiteLinks::VIDEOS_ROUTE);
    Route::getRoutes()->refreshNameLookups();

    expect(Videos::props('/bn/videos')['signedInHref'])->toBe('/app/videos');
});

it('stays under the ceiling of seven reads, however many videos there are', function (): void {
    SiteFixtures::setting('site.videos_per_page', 3);
    $topic = Videos::topic('heart')->id;
    $all = [];
    for ($number = 1; $number <= 8; $number++) {
        $all[] = $video = Videos::public(['topic_id' => $topic, 'published_at' => "2027-01-0{$number} 05:00:00+00"]);
        Videos::cover($video);
    }
    $video = $all[4];

    foreach (['/bn/videos', "/bn/videos?topic=heart&q=Sample&cursor={$video->id}", "/bn/videos/{$video->id}"] as $address) {
        expect(count(siteVideoReads($address)))->toBeLessThanOrEqual(7, $address);
    }
});

it('sets no cookie and starts no session', function (): void {
    $video = Videos::public();

    foreach (['/bn/videos', "/bn/videos/{$video->id}"] as $address) {
        $answer = $this->get($address)->assertOk();
        expect($answer->headers->getCookies())->toBe([])
            ->and($answer->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
            ->and(app('session')->driver()->isStarted())->toBeFalse();
    }
});

it('takes each of its two settings from the first to the last value of the range, and no other', function (string $key, int $default, int $first, int $last): void {
    $this->actingAs(User::factory()->create());
    FactorsFixtures::allowSettings();
    $settings = app(SettingsService::class);
    expect($settings->get($key))->toBe($default);

    foreach ([$first, $last] as $good) {
        $settings->set($key, $good, SettingScope::global(), 'test');
        expect($settings->fresh($key))->toBe($good);
    }
    foreach ([$first - 1, $last + 1] as $bad) {
        expect(fn () => $settings->set($key, $bad, SettingScope::global(), 'test'))->toThrow(InvalidSettingValue::class);
    }
})->with([['site.videos_per_page', 12, 3, 48], ['site.video_more_count', 8, 0, 24]]);
