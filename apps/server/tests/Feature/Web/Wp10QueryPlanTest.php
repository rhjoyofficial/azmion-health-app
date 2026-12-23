<?php

declare(strict_types=1);

use App\Modules\Admin\Actions\ReadLiveCms;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;

/*
 * The reads of the public website on a full CMS (plan-WP-10 decision 35): 2,000 entries and 3,000 topic links. No read
 * of one page goes through a whole table. Any index that serves is right (which one is the planner's to say); the sizes
 * are real and the statistics fresh, so nothing is switched off for the planner.
 */

beforeEach(function (): void {
    SiteFixtures::boot();
    $entry = CmsFixtures::entry('post', 'post-0', 'bn');
    // 1,000 posts, 940 pages, 30 services, 20 questions, 10 legal texts, half of each in either language.
    DB::statement(<<<'SQL'
        INSERT INTO cms_entries (id, kind, slug, locale, status, is_legal_draft)
        SELECT uuidv7(), k.kind, k.kind || '-' || n, l.locale, 'draft', k.kind = 'legal'
          FROM (VALUES ('post', 500), ('page', 470), ('service', 15), ('faq', 10), ('legal', 5)) k (kind, many)
          CROSS JOIN LATERAL generate_series(1, k.many) n CROSS JOIN (VALUES ('bn'), ('en')) l (locale)
        SQL);
    DB::statement(<<<'SQL'
        INSERT INTO cms_entry_versions (entry_id, version, title, blocks, edited_by)
        SELECT e.id, 1, e.slug, v.blocks, v.edited_by FROM cms_entries e CROSS JOIN cms_entry_versions v WHERE v.entry_id = ? AND e.id <> v.entry_id
        SQL, [$entry->id]);
    DB::statement(<<<'SQL'
        UPDATE cms_entries e SET status = 'published', published_version_id = v.id,
               published_at = timestamptz '2027-01-01 00:00+00' - split_part(e.slug, '-', 2)::int * interval '1 hour'
          FROM cms_entry_versions v WHERE v.entry_id = e.id AND e.id <> ?
        SQL, [$entry->id]);
    // 60 topics, three on each of 1,000 posts.
    DB::statement("INSERT INTO cms_topics (slug, name_bn, name_en, sort) SELECT 'topic-' || n, 'T' || n, 'T' || n, n FROM generate_series(0, 59) n");
    DB::statement(<<<'SQL'
        INSERT INTO cms_entry_topics (entry_id, topic_id, position)
        SELECT e.id, t.id, p FROM cms_entries e CROSS JOIN generate_series(1, 3) p
          JOIN cms_topics t ON t.slug = 'topic-' || ((split_part(e.slug, '-', 2)::int + p * 7) % 60)
         WHERE e.kind = 'post' AND e.slug <> 'post-0'
        SQL);
    foreach (['cms_entries', 'cms_entry_versions', 'cms_topics', 'cms_entry_topics'] as $table) {
        DB::statement("ANALYZE {$table}");
    }
});

/** The plans of every query $read runs, one node per line. */
function wp10Plans(Closure $read): string
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    $read(app(ReadLiveCms::class));
    $log = DB::getQueryLog();
    DB::disableQueryLog();
    expect($log)->not->toBe([]);

    return collect($log)->flatMap(fn (array $query): array => DB::select('EXPLAIN '.$query['query'], $query['bindings']))
        ->map(fn (object $row): string => $row->{'QUERY PLAN'})->implode("\n");
}

it('is held against tables of a real size', function (): void {
    expect(DB::table('cms_entries')->count())->toBeGreaterThanOrEqual(2000)
        ->and(DB::table('cms_entry_topics')->count())->toBeGreaterThanOrEqual(3000)
        ->and(app(ReadLiveCms::class)->posts('bn', 'post-20', 10, 'topic-7')['data'])->not->toBe([]);
});

it('reads no whole table of entries for one page', function (Closure $read): void {
    $plan = wp10Plans($read);

    expect($plan)->not->toContain('Seq Scan on cms_entries', $plan);
})->with([
    'an entry' => [fn (ReadLiveCms $reader) => $reader->page('page-7', 'bn')],
    'a post' => [fn (ReadLiveCms $reader) => $reader->post('post-7', 'bn', withTopics: true)],
    'the languages of an address' => [fn (ReadLiveCms $reader) => $reader->alternates('post', 'post-7')],
    'the services' => [fn (ReadLiveCms $reader) => $reader->listLive('service', 'bn')],
    'the questions of the home page' => [fn (ReadLiveCms $reader) => $reader->listLive('faq', 'bn', 5, 'faq')],
    'the menu' => [fn (ReadLiveCms $reader) => $reader->liveSlugs('legal', 'bn')],
]);

it('reads no whole table of topic links for one topic or one post', function (Closure $read): void {
    $plan = wp10Plans($read);

    expect($plan)->not->toContain('Seq Scan on cms_entry_topics', $plan)
        ->and($plan)->not->toContain('Seq Scan on cms_entries', $plan);
})->with([
    'the first page of a topic' => [fn (ReadLiveCms $reader) => $reader->posts('bn', null, 10, 'topic-7')],
    'a later page of a topic' => [fn (ReadLiveCms $reader) => $reader->posts('bn', 'post-20', 10, 'topic-7', true)],
    'the topics of a post' => [fn (ReadLiveCms $reader) => $reader->post('post-7', 'bn', withTopics: true)],
]);
