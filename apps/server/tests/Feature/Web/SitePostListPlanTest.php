<?php

declare(strict_types=1);

use App\Modules\Admin\Actions\ReadLiveCms;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;

/*
 * A page of the blog opens the texts it shows and no other (plan-WP-10 decision 35, repair R4-S2). The first picture of a
 * post is searched for in its text: done for every live post, it cost 147 ms at 5,000 posts of one language, against 3 ms
 * for the ten of the page. Held by what the database really read, on 10,000 posts with fresh statistics.
 */

beforeEach(function (): void {
    SiteFixtures::boot();
    $entry = CmsFixtures::entry('post', 'post-0', 'bn');
    DB::statement("INSERT INTO cms_entries (id, kind, slug, locale, status) SELECT uuidv7(), 'post', 'post-' || n, l.locale, 'draft' FROM generate_series(1, 5000) n CROSS JOIN (VALUES ('bn'), ('en')) l (locale)");
    DB::statement(<<<'SQL'
        INSERT INTO cms_entry_versions (entry_id, version, title, blocks, edited_by)
        SELECT e.id, 1, e.slug, v.blocks || jsonb_build_array(jsonb_build_object('type', 'image', 'fileId', e.id::text, 'alt', 'x')), v.edited_by
          FROM cms_entries e CROSS JOIN cms_entry_versions v WHERE v.entry_id = ? AND e.id <> v.entry_id
        SQL, [$entry->id]);
    DB::statement(<<<'SQL'
        UPDATE cms_entries e SET status = 'published', published_version_id = v.id,
               published_at = timestamptz '2027-01-01 00:00+00' - split_part(e.slug, '-', 2)::int * interval '1 hour'
          FROM cms_entry_versions v WHERE v.entry_id = e.id AND e.id <> ?
        SQL, [$entry->id]);
    DB::statement("INSERT INTO cms_topics (slug, name_bn, name_en, sort) VALUES ('heart', 'H', 'H', 1)");
    DB::statement("INSERT INTO cms_entry_topics (entry_id, topic_id, position) SELECT e.id, t.id, 1 FROM cms_entries e CROSS JOIN cms_topics t WHERE split_part(e.slug, '-', 2)::int % 10 = 5");
    foreach (['cms_entries', 'cms_entry_versions', 'cms_topics', 'cms_entry_topics'] as $table) {
        DB::statement("ANALYZE {$table}");
    }
});

/**
 * How many rows of a table a plan read, those it threw away again included.
 *
 * @param  array<string, mixed>  $node
 */
function sitePostListRowsRead(array $node, string $table): float
{
    $own = ($node['Relation Name'] ?? null) === $table
        ? ($node['Actual Rows'] + ($node['Rows Removed by Filter'] ?? 0)) * $node['Actual Loops'] : 0;

    return $own + array_sum(array_map(fn (array $child): float => sitePostListRowsRead($child, $table), $node['Plans'] ?? []));
}

it('opens the texts of the page it shows and no other', function (?string $after, ?string $topic, bool $withImage, string $first): void {
    DB::enableQueryLog();
    DB::flushQueryLog();
    $list = app(ReadLiveCms::class)->posts('bn', $after, 10, $topic, $withImage);
    $log = DB::getQueryLog();
    DB::disableQueryLog();
    expect($log)->toHaveCount(1)
        ->and($list['data'])->toHaveCount(10)
        ->and($list['data'][0]['slug'])->toBe($first)
        ->and($list['has_more'])->toBeTrue();

    $plan = json_decode(DB::select('EXPLAIN (ANALYZE, FORMAT JSON) '.$log[0]['query'], $log[0]['bindings'])[0]->{'QUERY PLAN'}, true, flags: JSON_THROW_ON_ERROR);

    // The ten, the one that tells whether an older page exists, and the post of the cursor.
    expect(sitePostListRowsRead($plan[0]['Plan'], 'cms_entry_versions'))->toBeGreaterThanOrEqual(11.0)->toBeLessThanOrEqual(12.0);
})->with([
    'the first page, as the home page and the blog ask' => [null, null, true, 'post-1'],
    'a page in the middle' => ['post-2500', null, true, 'post-2501'],
    'the first page of a topic' => [null, 'heart', true, 'post-5'],
    'a later page of a topic' => ['post-2505', 'heart', true, 'post-2515'],
    'the list of the API, without pictures' => ['post-2500', null, false, 'post-2501'],
]);
