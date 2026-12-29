<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use App\Modules\Admin\Models\CmsEntry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The database rules of the blog topics (plan-WP-10 decision 22a and "Database first"): cms_topics and cms_entry_topics.
 * Raw SQL, each rule refused and its allowed case. A value breaks exactly one rule (PostgreSQL names the CHECK that sorts
 * first, CLAUDE.md).
 */

const WP10_SCHEMA_MIGRATION = '2026_12_22_010000_create_cms_topics_tables';

/**
 * A topic by raw SQL; $over changes or adds columns.
 *
 * @param  array<string, mixed>  $over
 */
function wp10SchemaTopic(array $over = []): string
{
    return (string) DB::table('cms_topics')->insertGetId([
        'slug' => 'topic-'.bin2hex(random_bytes(4)), 'name_bn' => 'ডায়াবেটিস', 'name_en' => 'Diabetes', ...$over,
    ], 'id');
}

function wp10SchemaEntry(string $kind = 'post'): string
{
    return (string) CmsEntry::factory()->create(['kind' => $kind])->id;
}

function wp10SchemaLink(string $entryId, string $topicId, ?int $position = 1): void
{
    DB::table('cms_entry_topics')->insert(['entry_id' => $entryId, 'topic_id' => $topicId, 'position' => $position]);
}

function wp10SchemaMigration(string $direction): void
{
    $migration = require database_path('migrations/'.WP10_SCHEMA_MIGRATION.'.php');
    $migration->{$direction}();
}

// ----- cms_topics -----

it('fills the id, the order, the active flag and both times of a topic itself', function (): void {
    $row = DB::table('cms_topics')->where('id', wp10SchemaTopic())->first();

    expect($row->sort)->toBe(0)
        ->and($row->is_active)->toBeTrue()
        ->and($row->created_at)->not->toBeNull()
        ->and($row->updated_at)->toBe($row->created_at)
        ->and((int) DB::scalar('SELECT uuid_extract_version(?::uuid)', [$row->id]))->toBe(7);
});

it('takes a slug of small letters, digits and single hyphens, up to 80 characters', function (string $slug): void {
    schemaAccepts(fn () => wp10SchemaTopic(['slug' => $slug]));
})->with(['a', '7', 'heart', 'heart-care-2', str_repeat('a', 80)]);

it('refuses any other slug', function (string $slug): void {
    schemaRefuses(fn () => wp10SchemaTopic(['slug' => $slug]), 'cms_topics_slug_check');
})->with([
    'empty' => '', 'upper case' => 'Heart', 'a space' => 'heart care', 'a hyphen first' => '-heart', 'a hyphen last' => 'heart-',
    'two hyphens' => 'heart--care', 'Bangla' => 'হার্ট', 'a line break at the end' => "heart\n", 'a slash' => 'heart/care', '81 characters' => str_repeat('a', 81),
]);

it('refuses a second topic with the same slug', function (): void {
    wp10SchemaTopic(['slug' => 'heart']);

    schemaRefuses(fn () => wp10SchemaTopic(['slug' => 'heart']), 'cms_topics_slug_unique');
});

it('takes a name of 1 to 60 characters in each language and refuses a blank or a longer one', function (string $column): void {
    schemaAccepts(fn () => wp10SchemaTopic([$column => 'ক']));
    schemaAccepts(fn () => wp10SchemaTopic([$column => str_repeat('ক', 60)]));

    foreach (['', '   ', str_repeat('ক', 61)] as $bad) {
        schemaRefuses(fn () => wp10SchemaTopic([$column => $bad]), "cms_topics_{$column}_check");
    }
})->with(['name_bn', 'name_en']);

it('takes an order from 0 to 9999 and refuses the next one on both sides', function (): void {
    schemaAccepts(fn () => wp10SchemaTopic(['sort' => 0]));
    schemaAccepts(fn () => wp10SchemaTopic(['sort' => 9999]));

    schemaRefuses(fn () => wp10SchemaTopic(['sort' => -1]), 'cms_topics_sort_check');
    schemaRefuses(fn () => wp10SchemaTopic(['sort' => 10000]), 'cms_topics_sort_check');
});

it('takes no empty column', function (string $column): void {
    schemaRefuses(fn () => wp10SchemaTopic([$column => null]), 'null value in column "'.$column.'"');
})->with(['slug', 'name_bn', 'name_en', 'sort', 'is_active', 'created_at', 'updated_at']);

it('gives a changed topic a new row version, whoever writes it', function (): void {
    $id = wp10SchemaTopic();
    $before = DB::table('cms_topics')->where('id', $id)->value('updated_at');

    DB::table('cms_topics')->where('id', $id)->update(['is_active' => false]);

    expect(RowVersion::guards('cms_topics'))->toBeTrue()
        ->and(DB::scalar('SELECT updated_at > ?::timestamptz FROM cms_topics WHERE id = ?', [$before, $id]))->toBeTrue();
});

// ----- cms_entry_topics -----

it('holds the topics of a post at the places 1 to 5, and no other', function (): void {
    $post = wp10SchemaEntry();
    foreach ([1, 5] as $position) {
        schemaAccepts(fn () => wp10SchemaLink($post, wp10SchemaTopic(), $position));
    }

    schemaRefuses(fn () => wp10SchemaLink($post, wp10SchemaTopic(), 0), 'cms_entry_topics_position_check');
    schemaRefuses(fn () => wp10SchemaLink($post, wp10SchemaTopic(), 6), 'cms_entry_topics_position_check');
    schemaRefuses(fn () => wp10SchemaLink($post, wp10SchemaTopic(), null), 'null value in column "position"');
});

it('refuses the same topic twice on a post, and two topics at one place', function (): void {
    $post = wp10SchemaEntry();
    $topic = wp10SchemaTopic();
    wp10SchemaLink($post, $topic, 1);

    schemaRefuses(fn () => wp10SchemaLink($post, $topic, 2), 'cms_entry_topics_pkey');
    schemaRefuses(fn () => wp10SchemaLink($post, wp10SchemaTopic(), 1), 'cms_entry_topics_entry_id_position_unique');
    // Another post may use both the topic and the place.
    schemaAccepts(fn () => wp10SchemaLink(wp10SchemaEntry(), $topic, 1));
});

it('refuses a topic on an entry that is no post, in the words of the guard', function (string $kind): void {
    schemaRefuses(fn () => wp10SchemaLink(wp10SchemaEntry($kind), wp10SchemaTopic()), 'cms_entry_topics_post_guard: only a post has topics');
})->with(['page', 'faq', 'legal', 'service']);

it('refuses to move a link from a post to an entry that is no post, and lets it move to another post', function (): void {
    wp10SchemaLink($post = wp10SchemaEntry(), wp10SchemaTopic());
    $move = fn (string $to): int => DB::table('cms_entry_topics')->where('entry_id', $post)->update(['entry_id' => $to]);

    schemaRefuses(fn () => $move(wp10SchemaEntry('faq')), 'cms_entry_topics_post_guard');
    schemaAccepts(fn () => $move(wp10SchemaEntry()));
});

it('names only entries and topics that exist', function (): void {
    $nobody = '0193b6f2-7c1a-7000-8000-00000000ffff';

    schemaRefuses(fn () => wp10SchemaLink(wp10SchemaEntry(), $nobody), 'cms_entry_topics_topic_id_foreign');
    // The guard lets an unknown entry through, so that the foreign key gives its own answer.
    schemaRefuses(fn () => wp10SchemaLink($nobody, wp10SchemaTopic()), 'cms_entry_topics_entry_id_foreign');
});

it('keeps a topic that a post uses, and lets an unused one go', function (): void {
    wp10SchemaLink(wp10SchemaEntry(), $used = wp10SchemaTopic());
    $unused = wp10SchemaTopic();

    // ON DELETE RESTRICT may answer 23001 or 23503, by the version of PostgreSQL.
    $state = null;
    try {
        DB::transaction(fn () => DB::table('cms_topics')->where('id', $used)->delete());
    } catch (QueryException $refused) {
        $state = $refused->getCode();
    }

    expect($state)->toBeIn(['23001', '23503'])
        ->and(DB::table('cms_topics')->where('id', $unused)->delete())->toBe(1)
        ->and(DB::table('cms_topics')->where('id', $used)->exists())->toBeTrue();
});

it('takes the links of a deleted post along and leaves the topic', function (): void {
    wp10SchemaLink($post = wp10SchemaEntry(), $topic = wp10SchemaTopic());

    DB::table('cms_entries')->where('id', $post)->delete();

    expect(DB::table('cms_entry_topics')->count())->toBe(0)
        ->and(DB::table('cms_topics')->where('id', $topic)->exists())->toBeTrue();
});

it('has both times on a link', function (): void {
    wp10SchemaLink(wp10SchemaEntry(), wp10SchemaTopic());
    $row = DB::table('cms_entry_topics')->first();

    expect($row->created_at)->not->toBeNull()->and($row->updated_at)->not->toBeNull();
});

// ----- the migration -----

it('goes down and up again: nothing of it is left, and nothing else is touched', function (): void {
    wp10SchemaLink(wp10SchemaEntry(), wp10SchemaTopic());
    $entries = DB::table('cms_entries')->count();

    wp10SchemaMigration('down');

    expect(DB::scalar("SELECT to_regclass('public.cms_topics')"))->toBeNull()
        ->and(DB::scalar("SELECT to_regclass('public.cms_entry_topics')"))->toBeNull()
        ->and(DB::scalar("SELECT to_regproc('cms_entry_topics_post_guard')"))->toBeNull()
        ->and(DB::table('cms_entries')->count())->toBe($entries)
        ->and(RowVersion::guards('cms_entries'))->toBeTrue()
        ->and(DB::scalar("SELECT to_regproc('core_row_version')"))->not->toBeNull();

    wp10SchemaMigration('up');
    wp10SchemaLink(wp10SchemaEntry(), wp10SchemaTopic());

    expect(RowVersion::guards('cms_topics'))->toBeTrue()
        ->and(DB::table('cms_entry_topics')->count())->toBe(1);
    schemaRefuses(fn () => wp10SchemaLink(wp10SchemaEntry('faq'), wp10SchemaTopic()), 'cms_entry_topics_post_guard');
});
