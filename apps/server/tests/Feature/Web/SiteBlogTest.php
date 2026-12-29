<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;

/*
 * The blog (WB-07 and WB-08, plan-WP-10 decision 22, lead decisions T1 and T3): newest first, one topic at a time, a cursor
 * that is the slug of the last post, days and never moments, no author.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    SiteFixtures::setting('site.posts_per_page', 3);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** Live posts post-1 (oldest) to post-$count, one a day, in these languages. */
function siteBlogPosts(int $count, array $locales = ['bn']): void
{
    foreach ($locales as $locale) {
        for ($number = 1; $number <= $count; $number++) {
            SiteFixturesCms::live('post', "post-{$number}", $locale, at: sprintf('2027-01-%02d 20:00:00+00', $number));
        }
    }
}

/** Puts a topic on live posts, both languages. */
function siteBlogTopic(string $topic, string ...$slugs): void
{
    $row = SiteFixtures::topic($topic);
    foreach (DB::table('cms_entries')->where('kind', 'post')->whereIn('slug', $slugs)->pluck('id') as $id) {
        $place = 1 + DB::table('cms_entry_topics')->where('entry_id', $id)->count();
        DB::table('cms_entry_topics')->insert(['entry_id' => $id, 'topic_id' => $row->id, 'position' => $place]);
    }
}

function siteBlogOpen(): void
{
    SiteFixtures::setting('system.sample_mode', false);
    SiteFixtures::setting('site.indexing_enabled', true);
}

// ----- the list -----

it('lists the posts newest first with the Dhaka day, and leads to the older and the newest ones', function (): void {
    siteBlogPosts(5);

    $first = SiteFixturesCms::props('/bn/blog');
    $second = SiteFixturesCms::props((string) $first['olderHref']);

    expect(array_keys(array_diff_key($first, array_flip(['errors', 'brand', 'prefs', 'auth', 'sampleMode']))))
        ->toEqualCanonicalizing(['site', 'seo', 'posts', 'topics', 'currentTopic', 'allHref', 'olderHref', 'newestHref'])
        ->and(array_column($first['posts'], 'href'))->toBe(['/bn/blog/post-5', '/bn/blog/post-4', '/bn/blog/post-3'])
        // 20:00 UTC on the 5th is the 6th in Dhaka.
        ->and($first['posts'][0])->toBe(['title' => 'Title bn 1', 'summary' => 'Sample summary', 'href' => '/bn/blog/post-5', 'publishedOn' => '2027-01-06', 'picture' => null])
        ->and([$first['topics'], $first['currentTopic'], $first['allHref'], $first['olderHref'], $first['newestHref']])
        ->toBe([[], null, '/bn/blog', '/bn/blog?cursor=post-3', null])
        ->and(array_column($second['posts'], 'href'))->toBe(['/bn/blog/post-2', '/bn/blog/post-1'])
        ->and([$second['olderHref'], $second['newestHref']])->toBe([null, '/bn/blog']);
});

it('stands empty', function (): void {
    $props = SiteFixturesCms::props('/en/blog');

    expect([$props['posts'], $props['topics'], $props['olderHref']])->toBe([[], [], null])
        ->and($props['seo']['title'])->toBe('Health blog');
});

it('sends no moment, no id and no cursor but a slug', function (): void {
    siteBlogPosts(5);
    $ids = DB::table('cms_entries')->pluck('id')->merge(DB::table('cms_entry_versions')->pluck('id'));
    $body = (string) $this->get('/bn/blog')->getContent().(string) $this->get('/bn/blog/post-5')->getContent();

    expect($body)->not->toContain('20:00')->not->toContain('live_at')->not->toContain('changed_at')->not->toContain('edited');
    foreach ($ids as $id) {
        expect($body)->not->toContain((string) $id);
    }
});

it('gives the same body at two loads, so the browser keeps the list', function (): void {
    siteBlogPosts(5);
    $tag = (string) $this->get('/bn/blog?cursor=post-4')->assertOk()->headers->get('ETag');

    expect($tag)->not->toBe('')->and($this->get('/bn/blog?cursor=post-4')->headers->get('ETag'))->toBe($tag);
    $this->withHeaders(['If-None-Match' => $tag])->get('/bn/blog?cursor=post-4')->assertStatus(304);
});

it('shows the first picture of each post, looked up together', function (): void {
    siteBlogPosts(1);
    for ($number = 1; $number <= 2; $number++) {
        $picture = CmsFixtures::liveImage()->id;
        SiteFixtures::imageCopy($picture, 480, 30 * 1024);
        SiteFixtures::imageCopy($picture, 960, 90 * 1024);
        SiteFixturesCms::live('post', "picture-{$number}", version: ['blocks' => [CmsFixtures::imageBlock($picture, 'Alt words')]], at: "2027-01-1{$number} 05:00:00+00");
    }

    $posts = SiteFixturesCms::props('/bn/blog')['posts'];
    expect($posts[0]['picture'])->toBe(['url' => "/media/{$picture}/960", 'copies' => [
        ['url' => "/media/{$picture}/480", 'width' => 480], ['url' => "/media/{$picture}/960", 'width' => 960],
    ]])->and($posts[2]['picture'])->toBeNull()
        ->and(json_encode($posts))->not->toContain('Alt words')
        ->and(SiteFixturesCms::props('/bn/blog', SiteFixturesCms::lowData())['posts'][0]['picture'])->toBe(['url' => "/media/{$picture}/480", 'copies' => []]);
});

it('shows fewer posts in low data, never more than the list normally has', function (int $normal, int $low, int $shown): void {
    siteBlogPosts(12);
    SiteFixtures::setting('site.posts_per_page', $normal);
    SiteFixtures::setting('low_data.page_size', $low);

    expect(SiteFixturesCms::props('/bn/blog', SiteFixturesCms::lowData())['posts'])->toHaveCount($shown);
})->with([[10, 5, 5], [3, 5, 3]]);

// ----- cursor -----

it('leads a stale or crooked cursor to the first page, for a load and a visit alike', function (string $query, string $to): void {
    siteBlogPosts(5, ['bn', 'en']);
    siteBlogTopic('heart', 'post-1', 'post-2', 'post-5');
    SiteFixturesCms::live('post', 'only-english', 'en');
    CmsFixtures::entry('post', 'draft', 'bn');
    $tomorrow = CmsFixtures::entry('post', 'tomorrow', 'bn');
    CmsFixtures::schedule($tomorrow, CmsFixtures::newest($tomorrow), SiteFixturesCms::in('1 day'));
    DB::table('cms_entries')->where('slug', 'post-3')->update(['status' => 'draft']);

    $load = $this->withHeaders(['Referer' => 'https://evil.example/x'])->get("/bn/blog?{$query}");
    $visit = $this->withHeaders(SiteFixtures::visit())->get("/bn/blog?{$query}");

    expect($load->getStatusCode())->toBe(302)
        ->and($load->headers->get('Location'))->toBe(SiteFixtures::PUBLIC_URL.$to)
        ->and($visit->getStatusCode())->toBe(302)
        ->and($visit->headers->get('Location'))->toBe(SiteFixtures::PUBLIC_URL.$to);
})->with([
    'its post was unpublished' => ['cursor=post-3', '/bn/blog'],
    'a draft' => ['cursor=draft', '/bn/blog'],
    'scheduled' => ['cursor=tomorrow', '/bn/blog'],
    'the other language only' => ['cursor=only-english', '/bn/blog'],
    'unknown' => ['cursor=nothing-here', '/bn/blog'],
    'no slug' => ['cursor=%2Fadmin', '/bn/blog'],
    'too long' => ['cursor='.str_repeat('a', 300), '/bn/blog'],
    'a list' => ['cursor[]=post-4', '/bn/blog'],
    'empty' => ['cursor=', '/bn/blog'],
    'with a good topic' => ['topic=heart&cursor=draft&utm=x', '/bn/blog?topic=heart'],
]);

// ----- topics -----

it('shows one topic, keeps it over the pages and marks it', function (): void {
    siteBlogPosts(8);
    siteBlogTopic('heart', 'post-1', 'post-2', 'post-4', 'post-6', 'post-8');
    siteBlogTopic('child', 'post-3');

    $first = SiteFixturesCms::props('/bn/blog?topic=heart');
    $second = SiteFixturesCms::props((string) $first['olderHref']);

    expect(array_column($first['posts'], 'href'))->toBe(['/bn/blog/post-8', '/bn/blog/post-6', '/bn/blog/post-4'])
        ->and($first['topics'])->toBe([
            ['slug' => 'child', 'name' => 'বিষয় child', 'href' => '/bn/blog?topic=child'],
            ['slug' => 'heart', 'name' => 'বিষয় heart', 'href' => '/bn/blog?topic=heart'],
        ])
        ->and([$first['currentTopic'], $first['allHref'], $first['olderHref'], $first['newestHref']])
        ->toBe(['heart', '/bn/blog', '/bn/blog?topic=heart&cursor=post-4', null])
        ->and(array_column($second['posts'], 'href'))->toBe(['/bn/blog/post-2', '/bn/blog/post-1'])
        ->and([$second['olderHref'], $second['newestHref'], $second['currentTopic']])->toBe([null, '/bn/blog?topic=heart', 'heart']);
});

it('keeps the topic in the other language only where it has a live post', function (): void {
    siteBlogPosts(2, ['bn', 'en']);
    siteBlogTopic('heart', 'post-1');
    siteBlogTopic('child', 'post-2');
    DB::table('cms_entries')->where('slug', 'post-2')->where('locale', 'en')->update(['status' => 'draft']);

    $both = SiteFixturesCms::props('/bn/blog?topic=heart');
    $alone = SiteFixturesCms::props('/bn/blog?topic=child');

    expect($both['site']['languageHrefs'])->toBe(['bn' => '/bn/blog?topic=heart', 'en' => '/en/blog?topic=heart'])
        ->and(array_column($both['seo']['alternates'], 'href'))->toBe([SiteFixtures::PUBLIC_URL.'/bn/blog?topic=heart', SiteFixtures::PUBLIC_URL.'/en/blog?topic=heart'])
        ->and($alone['site']['languageHrefs'])->toBe(['bn' => '/bn/blog?topic=child', 'en' => '/en/blog'])
        ->and($alone['seo']['alternates'])->toBe([]);
});

it('is a page for a search engine as the bare list or as one topic, and as nothing else (decision 12)', function (string $query, string $robots, string $canonical): void {
    siteBlogPosts(5);
    siteBlogTopic('heart', 'post-1', 'post-2', 'post-4', 'post-5');
    siteBlogOpen();

    $seo = SiteFixturesCms::props("/bn/blog{$query}")['seo'];

    expect($seo['robots'])->toBe($robots)->and($seo['canonical'])->toBe(SiteFixtures::PUBLIC_URL.$canonical);
})->with([
    ['', 'index, follow', '/bn/blog'],
    ['?topic=heart', 'index, follow', '/bn/blog?topic=heart'],
    ['?cursor=post-4', 'noindex, follow', '/bn/blog'],
    ['?utm_source=x', 'noindex, follow', '/bn/blog'],
    ['?topic=heart&cursor=post-4', 'noindex, follow', '/bn/blog'],
    ['?topic=heart&utm_source=x', 'noindex, follow', '/bn/blog'],
]);

it('opens the whole list for an empty topic, as no page of its own (decision 8)', function (string $empty): void {
    siteBlogPosts(2);
    siteBlogTopic('heart', 'post-1');
    siteBlogOpen();

    $all = SiteFixturesCms::props('/bn/blog');
    $shown = SiteFixturesCms::props("/bn/blog?topic={$empty}");

    expect($shown['posts'])->toBe($all['posts'])->toHaveCount(2)
        ->and([$shown['currentTopic'], $shown['olderHref']])->toBe([null, null])
        ->and([$shown['seo']['robots'], $shown['seo']['canonical']])->toBe(['noindex, follow', SiteFixtures::PUBLIC_URL.'/bn/blog']);
    // The way out of a bad cursor drops the empty topic.
    $this->get("/bn/blog?topic={$empty}&cursor=no-post")->assertRedirect(SiteFixtures::PUBLIC_URL.'/bn/blog');
})->with(['nothing' => '', 'a space, which the app trims' => '%20']);

it('is closed while the website is closed, a topic too', function (): void {
    siteBlogPosts(1);
    siteBlogTopic('heart', 'post-1');

    expect(SiteFixturesCms::props('/bn/blog?topic=heart')['seo']['robots'])->toBe('noindex, nofollow');
});

it('puts nothing a visitor typed into a link or the head', function (): void {
    siteBlogPosts(5);
    $props = SiteFixturesCms::props('/bn/blog?next=typed-words&cursor=post-4');

    expect(json_encode($props))->not->toContain('typed-words');
});

it('stays under its ceiling: six reads, seven with a topic (decision 35)', function (): void {
    siteBlogPosts(5, ['bn', 'en']);
    siteBlogTopic('heart', 'post-1', 'post-2', 'post-4', 'post-5');
    foreach (['post-4', 'post-5'] as $slug) {
        SiteFixturesCms::live('post', "{$slug}-x", version: ['blocks' => [CmsFixtures::imageBlock(CmsFixtures::liveImage()->id)]]);
    }

    expect(count(SiteFixturesCms::pageReads('/bn/blog')))->toBeLessThanOrEqual(6)
        ->and(count(SiteFixturesCms::pageReads('/bn/blog?topic=heart')))->toBeLessThanOrEqual(7)
        ->and(count(SiteFixturesCms::pageReads('/bn/blog?topic=heart&cursor=post-4')))->toBeLessThanOrEqual(7);
});

// ----- a post -----

it('shows a post with its day, its active topics in the order of the editor and the health note, and nothing of who wrote it', function (): void {
    SiteFixtures::setting('site.health_note_text', ['bn' => 'সাধারণ তথ্য।', 'en' => 'General information.']);
    [$b, $off, $a] = [SiteFixtures::topic('b-first'), SiteFixtures::topic('off', ['is_active' => false]), SiteFixtures::topic('a-second')];
    $picture = CmsFixtures::liveImage()->id;
    foreach (['bn', 'en'] as $locale) {
        SiteFixtures::putTopics(SiteFixturesCms::live('post', 'tips', $locale, [
            'title' => "Tips {$locale}", 'summary' => 'In short', 'blocks' => [CmsFixtures::paragraph('Walk.'), CmsFixtures::imageBlock($picture)],
        ], at: '2027-01-12 20:00:00+00'), $b, $off, $a);
    }

    $props = SiteFixturesCms::props('/en/blog/tips');

    expect(array_keys(array_diff_key($props, array_flip(['errors', 'brand', 'prefs', 'auth', 'sampleMode']))))
        ->toEqualCanonicalizing(['site', 'seo', 'title', 'publishedOn', 'topics', 'blocks', 'healthNote'])
        ->and([$props['title'], $props['publishedOn'], $props['healthNote']])->toBe(['Tips en', '2027-01-13', 'General information.'])
        ->and($props['topics'])->toBe([
            ['slug' => 'b-first', 'name' => 'Topic b-first', 'href' => '/en/blog?topic=b-first'],
            ['slug' => 'a-second', 'name' => 'Topic a-second', 'href' => '/en/blog?topic=a-second'],
        ])
        ->and($props['blocks'][0])->toBe(CmsFixtures::paragraph('Walk.'))
        ->and([$props['seo']['ogType'], $props['seo']['description'], $props['seo']['ogImage']])->toBe(['article', 'In short', SiteFixtures::PUBLIC_URL."/media/{$picture}"])
        ->and($props['seo']['canonical'])->toBe(SiteFixtures::PUBLIC_URL.'/en/blog/tips')
        ->and($props['site']['languageHrefs'])->toBe(['bn' => '/bn/blog/tips', 'en' => '/en/blog/tips'])
        ->and(SiteFixturesCms::props('/bn/blog/tips')['healthNote'])->toBe('সাধারণ তথ্য।');
});

it('gives a post published again its new day', function (): void {
    $entry = SiteFixturesCms::live('post', 'tips', at: '2027-01-10 05:00:00+00');
    $again = CmsFixtures::version($entry, ['title' => 'Corrected']);
    CmsFixtures::schedule($entry, $again, '2027-01-14 05:00:00+00');

    $props = SiteFixturesCms::props('/bn/blog/tips');

    expect([$props['title'], $props['publishedOn']])->toBe(['Corrected', '2027-01-14']);
});

it('stays under the ceiling of a post: six reads, and one more for its pictures (decision 35)', function (): void {
    SiteFixtures::putTopics(SiteFixturesCms::live('post', 'words'), SiteFixtures::topic('heart'));
    SiteFixturesCms::live('post', 'pictures', version: ['blocks' => [
        CmsFixtures::imageBlock(CmsFixtures::liveImage()->id), CmsFixtures::imageBlock(CmsFixtures::liveImage()->id),
    ]]);

    expect(count(SiteFixturesCms::pageReads('/bn/blog/words')))->toBeLessThanOrEqual(6)
        ->and(count(SiteFixturesCms::pageReads('/bn/blog/pictures')))->toBeLessThanOrEqual(7);
});
