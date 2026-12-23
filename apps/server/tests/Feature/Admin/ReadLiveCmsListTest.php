<?php

declare(strict_types=1);

use App\Modules\Admin\Actions\ReadLiveCms;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;

/*
 * The reads group A of WP-10 adds to the one reader of live website content (plan-WP-10 decision 16, lead decisions T1 and
 * T3): lists with their texts, the languages of an address, the sitemap, the topics, and the posts with a topic, a picture
 * and a cursor that is the slug of the last post.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    $this->reader = app(ReadLiveCms::class);
});

/** @return list<string> */
function liveListSlugs(array $list): array
{
    return array_column($list, 'slug');
}

/** Three posts of one language, newest first: post-3, post-2, post-1. */
function liveListPosts(string $locale = 'bn', int $count = 3): void
{
    for ($number = 1; $number <= $count; $number++) {
        SiteFixturesCms::live('post', "post-{$number}", $locale, at: '2027-01-1'.$number.' 05:00:00+00');
    }
}

describe('listLive', function (): void {
    it('gives the live entries of one kind and language with their texts, in the order of the editor, then by slug', function (): void {
        SiteFixturesCms::live('service', 'lab', entry: ['sort' => 2]);
        SiteFixturesCms::live('service', 'video', entry: ['sort' => 1], version: ['title' => 'Video', 'summary' => 'By phone', 'blocks' => [CmsFixtures::paragraph('Talk.')]]);
        SiteFixturesCms::live('service', 'ambulance', entry: ['sort' => 2]);
        SiteFixturesCms::live('service', 'english-only', 'en');
        SiteFixturesCms::live('faq', 'questions');
        CmsFixtures::entry('service', 'draft', 'bn');
        $old = SiteFixturesCms::live('service', 'archived');
        DB::table('cms_entries')->where('id', $old->id)->update(['status' => 'archived']);
        $coming = CmsFixtures::entry('service', 'tomorrow', 'bn');
        CmsFixtures::schedule($coming, CmsFixtures::newest($coming), SiteFixturesCms::in('1 day'));

        $list = $this->reader->listLive('service', 'bn');

        expect(liveListSlugs($list))->toBe(['video', 'ambulance', 'lab'])
            ->and(array_keys($list[0]))->toEqualCanonicalizing(['kind', 'slug', 'locale', 'title', 'summary', 'blocks', 'seo', 'draft', 'live_at', 'changed_at'])
            ->and($list[0]['title'])->toBe('Video')
            ->and($list[0]['summary'])->toBe('By phone')
            ->and($list[0]['blocks'])->toBe([CmsFixtures::paragraph('Talk.')]);
    });

    it('gives a due schedule at once and never the text of a newer draft', function (): void {
        $entry = SiteFixturesCms::live('service', 'video', version: ['title' => 'Live now']);
        CmsFixtures::version($entry, ['title' => 'Only a draft']);
        $due = CmsFixtures::entry('service', 'due', 'bn');
        CmsFixtures::schedule($due, CmsFixtures::newest($due), SiteFixturesCms::in('1 hour'));

        expect(array_column($this->reader->listLive('service', 'bn'), 'title'))->toBe(['Live now']);
        $this->clock->advance('1 hour');
        expect(liveListSlugs($this->reader->listLive('service', 'bn')))->toBe(['due', 'video']);
    });

    it('gives only the first ones, and only entries that hold a block of a type, in one query', function (): void {
        SiteFixturesCms::live('faq', 'empty', entry: ['sort' => 1]);
        SiteFixturesCms::live('faq', 'first', entry: ['sort' => 2], version: ['blocks' => [CmsFixtures::paragraph(), SiteFixturesCms::faq('Why?')]]);
        SiteFixturesCms::live('faq', 'second', entry: ['sort' => 3], version: ['blocks' => [SiteFixturesCms::faq('How?')]]);

        expect(liveListSlugs($this->reader->listLive('faq', 'bn', 2)))->toBe(['empty', 'first'])
            ->and(liveListSlugs($this->reader->listLive('faq', 'bn', holding: 'faq')))->toBe(['first', 'second'])
            ->and(liveListSlugs($this->reader->listLive('faq', 'bn', 1, 'faq')))->toBe(['first'])
            ->and($this->reader->listLive('faq', 'bn', 0))->toBe([])
            ->and(SiteFixtures::queries(fn () => $this->reader->listLive('faq', 'bn')))->toHaveCount(1);
    });
});

it('names the languages in which an address is live', function (): void {
    SiteFixturesCms::live('page', 'both', 'bn');
    SiteFixturesCms::live('page', 'both', 'en');
    SiteFixturesCms::live('page', 'one', 'en');
    CmsFixtures::entry('page', 'one', 'bn');
    SiteFixturesCms::live('post', 'both', 'bn');

    expect($this->reader->alternates('page', 'both'))->toBe(['bn', 'en'])
        ->and($this->reader->alternates('page', 'one'))->toBe(['en'])
        ->and($this->reader->alternates('post', 'both'))->toBe(['bn'])
        ->and($this->reader->alternates('legal', 'both'))->toBe([])
        ->and(SiteFixtures::queries(fn () => $this->reader->alternates('page', 'both')))->toHaveCount(1);
});

describe('sitemapEntries', function (): void {
    it('gives every live page, post and legal text of a language with its Dhaka day, and nothing else of it', function (): void {
        // 20:00 UTC is 02:00 of the next day in Dhaka.
        SiteFixturesCms::live('page', 'about', at: '2027-01-10 20:00:00+00');
        SiteFixturesCms::live('post', 'tips', at: '2027-01-12 05:00:00+00');
        SiteFixturesCms::live('legal', 'privacy', at: '2027-01-11 05:00:00+00');
        SiteFixturesCms::live('faq', 'questions');
        SiteFixturesCms::live('service', 'video');
        SiteFixturesCms::live('page', 'english', 'en');
        CmsFixtures::entry('page', 'draft', 'bn');

        $queries = SiteFixtures::queries(function () use (&$entries): void {
            $entries = iterator_to_array($this->reader->sitemapEntries('bn'), false);
        });

        expect($entries)->toBe([
            ['kind' => 'legal', 'slug' => 'privacy', 'published_on' => '2027-01-11'],
            ['kind' => 'page', 'slug' => 'about', 'published_on' => '2027-01-11'],
            ['kind' => 'post', 'slug' => 'tips', 'published_on' => '2027-01-12'],
        ])->and($queries)->toHaveCount(1)
            ->and($queries[0])->not->toContain('blocks')->not->toContain('changed_at');
    });

    it('reads a long list in pieces and gives each address once', function (): void {
        $post = SiteFixturesCms::live('post', 'post-0');
        liveListMany($post->id, 1100);

        $queries = SiteFixtures::queries(function () use (&$slugs): void {
            $slugs = array_column(iterator_to_array($this->reader->sitemapEntries('bn'), false), 'slug');
        });

        expect($slugs)->toHaveCount(1101)->and(array_unique($slugs))->toHaveCount(1101)->and(count($queries))->toBe(3);
    });
});

/** Copies of one live post, made by the database: post-1 to post-$count, each a minute older than the one before. */
function liveListMany(string $entryId, int $count): void
{
    DB::statement(
        "INSERT INTO cms_entries (id, kind, slug, locale, status) SELECT uuidv7(), kind, 'post-' || n, locale, 'draft' FROM cms_entries, generate_series(1, {$count}) n WHERE id = ?",
        [$entryId],
    );
    DB::statement(
        "INSERT INTO cms_entry_versions (entry_id, version, title, blocks, edited_by)
         SELECT e.id, 1, v.title, v.blocks, v.edited_by FROM cms_entries e, cms_entry_versions v WHERE v.entry_id = ? AND e.kind = 'post' AND e.id <> v.entry_id",
        [$entryId],
    );
    DB::statement(
        "UPDATE cms_entries e SET status = 'published', published_version_id = v.id, published_at = timestamptz '2027-01-14 00:00+00' - split_part(e.slug, '-', 2)::int * interval '1 minute'
           FROM cms_entry_versions v WHERE v.entry_id = e.id AND e.id <> ? AND e.kind = 'post'",
        [$entryId],
    );
}

describe('topics', function (): void {
    it('lists the active topics with a live post in this language, in the order of the admin, in one query', function (): void {
        [$heart, $child, $off, $coming, $english] = [
            SiteFixtures::topic('heart', ['sort' => 2]), SiteFixtures::topic('child', ['sort' => 1]),
            SiteFixtures::topic('off', ['is_active' => false]), SiteFixtures::topic('coming'), SiteFixtures::topic('english', ['sort' => 0]),
        ];
        SiteFixtures::topic('unused');
        SiteFixtures::putTopics(SiteFixturesCms::live('post', 'one'), $heart, $child, $off);
        SiteFixtures::putTopics(SiteFixturesCms::live('post', 'two'), $heart);
        SiteFixtures::putTopics(SiteFixturesCms::live('post', 'three', 'en'), $english);
        $tomorrow = CmsFixtures::entry('post', 'tomorrow', 'bn');
        CmsFixtures::schedule($tomorrow, CmsFixtures::newest($tomorrow), SiteFixturesCms::in('1 day'));
        SiteFixtures::putTopics($tomorrow, $coming);

        expect($this->reader->liveTopics('bn'))->toBe([
            ['slug' => 'child', 'name' => 'বিষয় child'], ['slug' => 'heart', 'name' => 'বিষয় heart'],
        ])->and($this->reader->liveTopics('en'))->toBe([['slug' => 'english', 'name' => 'Topic english']])
            ->and(SiteFixtures::queries(fn () => $this->reader->liveTopics('bn')))->toHaveCount(1);
    });

    it('gives a post its active topics in the order of the editor with one more query, and none when nobody asks', function (): void {
        $topics = [SiteFixtures::topic('b-second'), SiteFixtures::topic('off', ['is_active' => false]), SiteFixtures::topic('a-third')];
        SiteFixtures::putTopics(SiteFixturesCms::live('post', 'one', 'en'), ...$topics);

        expect($this->reader->post('one', 'en', withTopics: true)['topics'] ?? null)->toBe([
            ['slug' => 'b-second', 'name' => 'Topic b-second'], ['slug' => 'a-third', 'name' => 'Topic a-third'],
        ])->and($this->reader->post('one', 'en'))->not->toHaveKey('topics')
            ->and($this->reader->post('one', 'bn', withTopics: true))->toBeNull()
            ->and(SiteFixtures::queries(fn () => $this->reader->post('one', 'en', withTopics: true)))->toHaveCount(2)
            ->and(SiteFixtures::queries(fn () => $this->reader->post('one', 'en')))->toHaveCount(1);
    });
});

describe('posts', function (): void {
    it('never selects the text of a post, and names no moment of a change', function (bool $withImage): void {
        liveListPosts();

        $queries = SiteFixtures::queries(function () use (&$list, $withImage): void {
            $list = $this->reader->posts('bn', null, 2, withImage: $withImage);
        });

        expect($queries)->toHaveCount(1)
            // The one place that names the column takes the picture out of it (jsonb_path_query_first).
            ->and(substr_count($queries[0], 'blocks'))->toBe($withImage ? 1 : 0)
            ->and(array_keys($list['data'][0]))->toEqualCanonicalizing(['slug', 'locale', 'title', 'summary', 'live_at', ...($withImage ? ['image_file_id'] : [])])
            ->and(liveListSlugs($list['data']))->toBe(['post-3', 'post-2']);
    })->with(['plain' => false, 'with the first picture' => true]);

    it('gives the first picture of each post, small letters, null when it has none', function (): void {
        $first = CmsFixtures::liveImage()->id;
        SiteFixturesCms::live('post', 'pictures', version: ['blocks' => [
            CmsFixtures::paragraph(), CmsFixtures::imageBlock(strtoupper($first)), CmsFixtures::imageBlock(CmsFixtures::liveImage()->id),
        ]], at: SiteFixturesCms::ago('1 minute'));
        SiteFixturesCms::live('post', 'words');

        expect(array_column($this->reader->posts('bn', null, 5, withImage: true)['data'], 'image_file_id', 'slug'))->toBe(['pictures' => $first, 'words' => null]);
    });

    it('goes on after the slug of the last post, and says when there is no more', function (): void {
        liveListPosts();

        $first = $this->reader->posts('bn', null, 2);
        $second = $this->reader->posts('bn', $first['next_cursor'], 2);

        expect($first['next_cursor'])->toBe('post-2')->and($first['has_more'])->toBeTrue()
            ->and(liveListSlugs($second['data']))->toBe(['post-1'])
            ->and($second['next_cursor'])->toBeNull()->and($second['has_more'])->toBeFalse()
            ->and(SiteFixtures::queries(fn () => $this->reader->posts('bn', 'post-2', 2)))->toHaveCount(1);
    });

    it('answers an empty page after the oldest post, not a stale cursor', function (): void {
        liveListPosts();

        expect($this->reader->posts('bn', 'post-1', 2))->toBe(['data' => [], 'next_cursor' => null, 'has_more' => false]);
    });

    it('walks posts of the same microsecond once each', function (): void {
        foreach (['a', 'b', 'c', 'd', 'e'] as $slug) {
            SiteFixturesCms::live('post', $slug, at: '2027-01-11 05:00:00.123456+00');
        }

        [$seen, $cursor] = [[], null];
        do {
            $page = $this->reader->posts('bn', $cursor, 2);
            $seen = [...$seen, ...liveListSlugs($page['data'])];
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);

        expect($seen)->toBe(['e', 'd', 'c', 'b', 'a']);
    });

    it('refuses a cursor whose post is not live in this language now', function (Closure $prepare, string $cursor): void {
        liveListPosts();
        $prepare();

        expect(fn () => $this->reader->posts('bn', $cursor, 2))->toThrow(InvalidArgumentException::class);
    })->with([
        'unpublished between two reads' => [fn () => DB::table('cms_entries')->where('slug', 'post-2')->update(['status' => 'draft']), 'post-2'],
        'archived' => [fn () => DB::table('cms_entries')->where('slug', 'post-2')->update(['status' => 'archived']), 'post-2'],
        'a draft' => [fn () => CmsFixtures::entry('post', 'draft', 'bn'), 'draft'],
        'scheduled for tomorrow' => [function (): void {
            $entry = CmsFixtures::entry('post', 'tomorrow', 'bn');
            CmsFixtures::schedule($entry, CmsFixtures::newest($entry), SiteFixturesCms::in('1 day'));
        }, 'tomorrow'],
        'live in the other language only' => [fn () => SiteFixturesCms::live('post', 'english', 'en'), 'english'],
        'a page' => [fn () => SiteFixturesCms::live('page', 'about'), 'about'],
        'unknown' => [fn () => null, 'nothing'],
        'no slug' => [fn () => null, 'Post 2'],
        'not even text' => [fn () => null, "post-2\xff"],
        'empty' => [fn () => null, ''],
        'the cursor of before' => [fn () => null, rtrim(base64_encode('{"t":"2027-01-12T05:00:00.000000Z","id":"0193b6f2-7c1a-7000-8000-000000000001"}'), '=')],
    ]);

    it('shows one active topic only, newest first, and keeps it over the pages', function (): void {
        liveListPosts(count: 4);
        $heart = SiteFixtures::topic('heart');
        $off = SiteFixtures::topic('off', ['is_active' => false]);
        foreach (DB::table('cms_entries')->whereIn('slug', ['post-1', 'post-2', 'post-4'])->pluck('id') as $id) {
            DB::table('cms_entry_topics')->insert([
                ['entry_id' => $id, 'topic_id' => $heart->id, 'position' => 1], ['entry_id' => $id, 'topic_id' => $off->id, 'position' => 2],
            ]);
        }

        $first = $this->reader->posts('bn', null, 2, 'heart');

        expect(liveListSlugs($first['data']))->toBe(['post-4', 'post-2'])
            ->and($first['next_cursor'])->toBe('post-2')
            ->and(liveListSlugs($this->reader->posts('bn', 'post-2', 2, 'heart')['data']))->toBe(['post-1'])
            ->and($this->reader->posts('bn', null, 2, 'off')['data'])->toBe([])
            ->and($this->reader->posts('bn', null, 2, 'unknown')['data'])->toBe([])
            ->and(SiteFixtures::queries(fn () => $this->reader->posts('bn', 'post-2', 2, 'heart', true)))->toHaveCount(1);
    });
});
