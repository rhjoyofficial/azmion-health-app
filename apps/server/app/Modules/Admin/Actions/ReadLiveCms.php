<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * The one reader of live website content (plan-WP-09 decisions 41 and 45, plan-WP-10 decision 16). The live version is
 * decided at read time: the scheduled version once its time has come, else the published version while the status is
 * `published`, else none; an archived entry is never live. So a schedule goes live at its minute with no job
 * (PromoteScheduledCms only folds it in later). `live_at` is when the live version went live (the due schedule's time, or
 * the publish time), `changed_at` when that version was written. Both are moments for the server only: a public answer
 * gives the Dhaka day of `live_at` and never `changed_at` (lead decision T3). `sort` never leaves these queries, nor any
 * id or editor. Posts are listed newest live first, keyset on (live_at, slug), which never skips or repeats a post.
 *
 * @phpstan-type LiveEntry array{kind: string, slug: string, locale: string, title: string, summary: string|null, blocks: list<array<string, mixed>>, seo: array{title: string|null, description: string|null}, draft: bool, live_at: CarbonImmutable, changed_at: CarbonImmutable}
 * @phpstan-type Topic array{slug: string, name: string}
 */
final class ReadLiveCms
{
    /** The columns of a whole entry. */
    private const string FULL = 'l.id, l.kind, l.slug, l.locale, l.is_legal_draft, l.live_at, v.title, v.summary, v.blocks, v.seo, v.created_at AS changed_at';

    /** The columns of a post in a list: never its text. */
    private const string CARD = 'l.slug, l.locale, l.live_at, v.title, v.summary';

    /** The file id of the first picture of a text, taken out by the database: the text itself is not sent. */
    private const string FIRST_IMAGE = <<<'SQL'
        , lower(jsonb_path_query_first(v.blocks, '$[*] ? (@.type == "image").fileId') #>> '{}') AS image_file_id
        SQL;

    /** The most entries a list without pages gives. */
    private const int LIST_LIMIT = 200;

    /** How many addresses the sitemap reads at a time. */
    private const int SITEMAP_CHUNK = 500;

    /** The kinds with an address of their own; a service and a FAQ topic stand on a page they share. */
    private const array ADDRESS_KINDS = ['legal', 'page', 'post'];

    public function __construct(private readonly Clock $clock) {}

    /**
     * A page, FAQ, legal text or service card (the kinds of /api/v1/cms/pages/{slug}, departure E-1: one per slug).
     *
     * @return LiveEntry|null
     */
    public function page(string $slug, string $locale): ?array
    {
        $row = $this->one(CreateCmsEntry::PAGE_KINDS, $slug, $locale);

        return $row === null ? null : self::entry($row);
    }

    /**
     * @param  bool  $withTopics  the active topics of the post too, in the order of the editor: one more query
     * @return array{kind: string, slug: string, locale: string, title: string, summary: string|null, blocks: list<array<string, mixed>>, seo: array{title: string|null, description: string|null}, draft: bool, live_at: CarbonImmutable, changed_at: CarbonImmutable, topics?: list<Topic>}|null
     */
    public function post(string $slug, string $locale, bool $withTopics = false): ?array
    {
        $row = $this->one(['post'], $slug, $locale);
        if ($row === null) {
            return null;
        }
        if (! $withTopics) {
            return self::entry($row);
        }

        $name = self::nameColumn($locale);
        $topics = DB::select(<<<SQL
            SELECT t.slug, {$name} AS name
              FROM cms_entry_topics et
              JOIN cms_topics t ON t.id = et.topic_id
             WHERE et.entry_id = ? AND t.is_active
             ORDER BY et.position
            SQL, [$row->id]);

        return [...self::entry($row), 'topics' => self::topics($topics)];
    }

    /**
     * Live posts of one language, newest live first. $after is the cursor of the page before (`next_cursor`), or null for
     * the first page. The cursor is the slug of the last post, which is its public address, and nothing else (lead decision
     * T1): the time to go on from is looked up here, in the same query and by the same rule of "live".
     *
     * @param  string|null  $topicSlug  only the posts of this active topic
     * @param  bool  $withImage  each row also carries image_file_id, its first picture
     * @return array{data: list<array{slug: string, locale: string, title: string, summary: string|null, live_at: CarbonImmutable, image_file_id?: string|null}>, next_cursor: string|null, has_more: bool}
     *
     * @throws InvalidArgumentException when the cursor is no slug, or its post is not live in this language (any more)
     */
    public function posts(string $locale, ?string $after, int $limit, ?string $topicSlug = null, bool $withImage = false): array
    {
        // The rows of the page are chosen first, from the entries alone; only their texts are opened then. An entry always has
        // the version it names (a foreign key), so opening them later loses no row.
        [$entries, $bindings] = $this->liveEntries(['post'], $locale);
        $sql = "SELECT l.* FROM ({$entries}) l WHERE l.live_version_id IS NOT NULL";
        if ($topicSlug !== null) {
            $sql .= <<<'SQL'
                 AND l.id IN (
                    SELECT et.entry_id FROM cms_entry_topics et JOIN cms_topics t ON t.id = et.topic_id
                     WHERE t.slug = ? AND t.is_active)
                SQL;
            $bindings[] = $topicSlug;
        }
        $order = ' ORDER BY l.live_at DESC, l.slug DESC';
        $columns = self::CARD.($withImage ? self::FIRST_IMAGE : '');
        $open = "SELECT {$columns} FROM (";
        $join = "{$order} LIMIT ?) l JOIN cms_entry_versions v ON v.id = l.live_version_id AND v.entry_id = l.id";

        if ($after === null) {
            $rows = DB::select($open.$sql.$join.$order, [...$bindings, $limit + 1]);
        } else {
            if (strlen($after) > CreateCmsEntry::SLUG_MAX || preg_match(CreateCmsEntry::SLUG_PATTERN, $after) !== 1) {
                throw self::staleCursor();
            }
            // One row at least while the post of the cursor is live, an empty one when nothing is older; none = a stale cursor.
            [$mark, $markBindings] = $this->liveSql(['post'], $locale, 'l.live_at, l.slug');
            $rows = DB::select(<<<SQL
                SELECT older.*
                  FROM ({$mark} AND l.slug = ?) mark
                  LEFT JOIN LATERAL ({$open}{$sql} AND (l.live_at, l.slug) < (mark.live_at, mark.slug){$join}) older ON true
                 ORDER BY older.live_at DESC, older.slug DESC
                SQL, [...$markBindings, $after, ...$bindings, $limit + 1]);
            if ($rows === []) {
                throw self::staleCursor();
            }
            $rows = array_values(array_filter($rows, fn (stdClass $row): bool => $row->slug !== null));
        }

        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return [
            'data' => array_values(array_map(fn (stdClass $row): array => [
                'slug' => (string) $row->slug,
                'locale' => (string) $row->locale,
                'title' => (string) $row->title,
                'summary' => $row->summary === null ? null : (string) $row->summary,
                'live_at' => CarbonImmutable::parse((string) $row->live_at),
                ...($withImage ? ['image_file_id' => is_string($row->image_file_id) ? $row->image_file_id : null] : []),
            ], $rows)),
            'next_cursor' => $hasMore && $last !== null ? (string) $last->slug : null,
            'has_more' => $hasMore,
        ];
    }

    /**
     * The live entries of one kind and language with their titles, for the menu and the footer (plan-WP-10 decision 19): in
     * the editor's order, then by slug. It runs on every page view, so it never reads a text (`blocks`).
     *
     * @return list<array{slug: string, title: string}>
     */
    public function liveSlugs(string $kind, string $locale): array
    {
        [$sql, $bindings] = $this->liveSql([$kind], $locale, 'l.slug, v.title');
        $rows = DB::select($sql.' ORDER BY l.sort, l.slug LIMIT ?', [...$bindings, self::LIST_LIMIT]);

        return array_values(array_map(fn (stdClass $row): array => ['slug' => (string) $row->slug, 'title' => (string) $row->title], $rows));
    }

    /**
     * The live entries of one kind and language with their texts: the services page, the FAQ. In the editor's order, then
     * by slug; at most 200.
     *
     * @param  int  $limit  only the first of them: the home page shows a few and need not read every text
     * @param  string|null  $holding  only entries with a block of this type, for example `faq`
     * @return list<LiveEntry>
     */
    public function listLive(string $kind, string $locale, int $limit = self::LIST_LIMIT, ?string $holding = null): array
    {
        [$sql, $bindings] = $this->liveSql([$kind], $locale);
        if ($holding !== null) {
            $sql .= <<<'SQL'
                 AND jsonb_path_exists(v.blocks, '$[*] ? (@.type == $type)', jsonb_build_object('type', ?::text))
                SQL;
            $bindings[] = $holding;
        }
        $rows = DB::select($sql.' ORDER BY l.sort, l.slug LIMIT ?', [...$bindings, max(0, min($limit, self::LIST_LIMIT))]);

        return array_values(array_map(self::entry(...), $rows));
    }

    /**
     * The languages in which this address is live, for the language link and hreflang.
     *
     * @return list<string>
     */
    public function alternates(string $kind, string $slug): array
    {
        [$sql, $bindings] = $this->liveSql([$kind], null, 'l.locale');
        $rows = DB::select($sql.' AND l.slug = ? ORDER BY l.locale', [...$bindings, $slug]);

        return array_values(array_map(fn (stdClass $row): string => (string) $row->locale, $rows));
    }

    /**
     * Every live page, post and legal text of one language for the sitemap, read in pieces: the Dhaka day of publishing,
     * never a last change (lead decision T3), never a text. The pages `home` and `services` are among them although their
     * address is not their slug: the home page and the services page show them (decision 17).
     *
     * @return Generator<int, array{kind: string, slug: string, published_on: string}>
     */
    public function sitemapEntries(string $locale): Generator
    {
        $kind = $slug = '';
        do {
            [$sql, $bindings] = $this->liveSql(self::ADDRESS_KINDS, $locale, 'l.kind, l.slug, l.live_at');
            $rows = DB::select(
                $sql.' AND (l.kind, l.slug) > (?, ?) ORDER BY l.kind, l.slug LIMIT ?',
                [...$bindings, $kind, $slug, self::SITEMAP_CHUNK],
            );
            foreach ($rows as $row) {
                [$kind, $slug] = [(string) $row->kind, (string) $row->slug];
                yield ['kind' => $kind, 'slug' => $slug, 'published_on' => DhakaTime::date(CarbonImmutable::parse((string) $row->live_at))];
            }
        } while (count($rows) === self::SITEMAP_CHUNK);
    }

    /**
     * The active topics that have a live post in this language, in the order of the admin, in one query. It is also the
     * list a topic in an address is held against: a topic that is not in it does not exist for a visitor.
     *
     * @return list<Topic>
     */
    public function liveTopics(string $locale): array
    {
        $name = self::nameColumn($locale);
        [$live, $bindings] = $this->liveSql(['post'], $locale, 'l.id');

        return self::topics(DB::select(<<<SQL
            SELECT t.slug, {$name} AS name
              FROM cms_topics t
             WHERE t.is_active
               AND t.id IN (SELECT et.topic_id FROM cms_entry_topics et JOIN ({$live}) post ON post.id = et.entry_id)
             ORDER BY t.sort, t.slug
            SQL, $bindings));
    }

    /** @param  list<string>  $kinds */
    private function one(array $kinds, string $slug, string $locale): ?stdClass
    {
        [$sql, $bindings] = $this->liveSql($kinds, $locale);
        $row = DB::select($sql.' AND l.slug = ? ORDER BY l.id LIMIT 1', [...$bindings, $slug])[0] ?? null;

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * A row of the columns FULL as every caller gets it: without its id.
     *
     * @return LiveEntry
     */
    private static function entry(stdClass $row): array
    {
        /** @var list<array<string, mixed>> $blocks */
        $blocks = json_decode((string) $row->blocks, true, flags: JSON_THROW_ON_ERROR);
        $seo = $row->seo === null ? [] : json_decode((string) $row->seo, true, flags: JSON_THROW_ON_ERROR);

        return [
            'kind' => (string) $row->kind,
            'slug' => (string) $row->slug,
            'locale' => (string) $row->locale,
            'title' => (string) $row->title,
            'summary' => $row->summary === null ? null : (string) $row->summary,
            'blocks' => $blocks,
            'seo' => [
                'title' => is_array($seo) && is_string($seo['title'] ?? null) ? $seo['title'] : null,
                'description' => is_array($seo) && is_string($seo['description'] ?? null) ? $seo['description'] : null,
            ],
            'draft' => $row->kind === 'legal' && (bool) $row->is_legal_draft,
            'live_at' => CarbonImmutable::parse((string) $row->live_at),
            'changed_at' => CarbonImmutable::parse((string) $row->changed_at),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<Topic>
     */
    private static function topics(array $rows): array
    {
        $topics = [];
        foreach ($rows as $row) {
            if ($row instanceof stdClass) {
                $topics[] = ['slug' => (string) $row->slug, 'name' => (string) $row->name];
            }
        }

        return $topics;
    }

    /** @return literal-string */
    private static function nameColumn(string $locale): string
    {
        return $locale === 'en' ? 't.name_en' : 't.name_bn';
    }

    private static function staleCursor(): InvalidArgumentException
    {
        return new InvalidArgumentException('This cursor does not belong to this list. Start again without it.');
    }

    /**
     * The live rows of some kinds in one language (null: in every language), with their live version joined. The caller adds
     * conditions with " AND ..." and its order.
     *
     * @param  list<string>  $kinds
     * @param  literal-string  $columns  of l (the entry) and v (its live version)
     * @return array{string, list<mixed>}
     */
    private function liveSql(array $kinds, ?string $locale, string $columns = self::FULL): array
    {
        [$entries, $bindings] = $this->liveEntries($kinds, $locale);
        $sql = <<<SQL
            SELECT {$columns}
              FROM ({$entries}) l
              JOIN cms_entry_versions v ON v.id = l.live_version_id AND v.entry_id = l.id
             WHERE l.live_version_id IS NOT NULL
            SQL;

        return [$sql, $bindings];
    }

    /**
     * The one rule of what is live: each entry with its live version and since when, both null while nothing is live.
     *
     * @param  list<string>  $kinds
     * @return array{literal-string, list<mixed>}
     */
    private function liveEntries(array $kinds, ?string $locale): array
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $marks = implode(', ', array_fill(0, count($kinds), '?'));
        $language = $locale === null ? '' : ' AND e.locale = ?';
        $sql = <<<SQL
            SELECT e.id, e.kind, e.slug, e.locale, e.is_legal_draft, e.sort,
                   CASE WHEN e.scheduled_for <= ?::timestamptz THEN e.scheduled_version_id
                        WHEN e.status = 'published' THEN e.published_version_id END AS live_version_id,
                   CASE WHEN e.scheduled_for <= ?::timestamptz THEN e.scheduled_for
                        WHEN e.status = 'published' THEN e.published_at END AS live_at
              FROM cms_entries e
             WHERE e.kind IN ({$marks}){$language} AND e.status <> 'archived'
            SQL;

        return [$sql, [$now, $now, ...$kinds, ...($locale === null ? [] : [$locale])]];
    }
}
