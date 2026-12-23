<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * The one reader of live website content (plan-WP-09 decisions 41 and 45). The live version is decided at read time:
 * the scheduled version once its time has come, else the published version while the status is `published`, else
 * none; an archived entry is never live. So a schedule goes live at its minute with no job (PromoteScheduledCms only
 * folds it in later). Each answer also gives `live_at` (when the live version went live: the due schedule's time, or
 * the publish time) and `changed_at` (when that version was written). `sort` never leaves these queries, nor any id
 * or editor. Posts are listed newest live first, keyset on (live_at, id), which never skips or repeats a post.
 */
final class ReadLiveCms
{
    /** The columns of a whole entry. */
    private const string FULL = 'l.id, l.kind, l.slug, l.locale, l.is_legal_draft, l.live_at, v.title, v.summary, v.blocks, v.seo, v.created_at AS changed_at';

    /** The most entries a list without pages gives. */
    private const int LIST_LIMIT = 200;

    public function __construct(private readonly Clock $clock) {}

    /**
     * A page, FAQ, legal text or service card (the kinds of /api/v1/cms/pages/{slug}, departure E-1: one per slug).
     *
     * @return array{kind: string, slug: string, locale: string, title: string, summary: string|null, blocks: list<array<string, mixed>>, seo: array{title: string|null, description: string|null}, draft: bool, live_at: CarbonImmutable, changed_at: CarbonImmutable}|null
     */
    public function page(string $slug, string $locale): ?array
    {
        return $this->one(CreateCmsEntry::PAGE_KINDS, $slug, $locale);
    }

    /**
     * @param  bool  $withTopics  the active topics of the post too, in the order of the editor (group A of WP-10)
     * @return array{kind: string, slug: string, locale: string, title: string, summary: string|null, blocks: list<array<string, mixed>>, seo: array{title: string|null, description: string|null}, draft: bool, live_at: CarbonImmutable, changed_at: CarbonImmutable, topics?: list<array{slug: string, name: string}>}|null
     */
    public function post(string $slug, string $locale, bool $withTopics = false): ?array
    {
        if ($withTopics) {
            throw self::notBuilt('post() with topics');
        }

        return $this->one(['post'], $slug, $locale);
    }

    /**
     * Live posts of one language, newest live first. $after is the cursor of the last post of the page before
     * (from nextCursor), or null for the first page.
     *
     * @param  string|null  $topicSlug  only the posts of this active topic (group A of WP-10)
     * @param  bool  $withImage  each row also carries image_file_id, its first picture (group A of WP-10)
     * @return array{data: list<array{slug: string, locale: string, title: string, summary: string|null, live_at: CarbonImmutable, changed_at: CarbonImmutable, image_file_id?: string|null}>, next_cursor: string|null, has_more: bool}
     *
     * @throws InvalidArgumentException when the cursor is not one this list gave
     */
    public function posts(string $locale, ?string $after, int $limit, ?string $topicSlug = null, bool $withImage = false): array
    {
        if ($topicSlug !== null || $withImage) {
            throw self::notBuilt('posts() of a topic or with pictures');
        }

        [$sql, $bindings] = $this->liveSql(['post'], $locale);
        if ($after !== null) {
            [$at, $id] = self::readCursor($after);
            $sql .= ' AND (l.live_at, l.id) < (?::timestamptz, ?::uuid)';
            array_push($bindings, $at, $id);
        }
        $sql .= ' ORDER BY l.live_at DESC, l.id DESC LIMIT ?';
        $bindings[] = $limit + 1;

        $rows = DB::select($sql, $bindings);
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
                'changed_at' => CarbonImmutable::parse((string) $row->changed_at),
            ], $rows)),
            'next_cursor' => $hasMore && $last !== null ? self::cursor((string) $last->live_at, (string) $last->id) : null,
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

    // The next four are signatures of round 1 of plan-WP-10 (decision 16): group A builds them, tests first. No route calls
    // one before that.

    /**
     * The live entries of one kind and language with their texts: the services page, the FAQ, the legal list. In the
     * editor's order, then by slug; at most 200.
     *
     * @return list<array{kind: string, slug: string, locale: string, title: string, summary: string|null, blocks: list<array<string, mixed>>, seo: array{title: string|null, description: string|null}, draft: bool, live_at: CarbonImmutable, changed_at: CarbonImmutable}>
     */
    public function listLive(string $kind, string $locale): array
    {
        throw self::notBuilt('listLive()');
    }

    /**
     * The languages in which this address is live, for the language link and hreflang.
     *
     * @return list<string>
     */
    public function alternates(string $kind, string $slug): array
    {
        throw self::notBuilt('alternates()');
    }

    /**
     * Every live address of one language for the sitemap, read in pieces: the Dhaka day of publishing, never a last change
     * (lead decision T3), never a text.
     *
     * @return iterable<array{kind: string, slug: string, published_on: string}>
     */
    public function sitemapEntries(string $locale): iterable
    {
        throw self::notBuilt('sitemapEntries()');
    }

    /**
     * The active topics that have a live post in this language, in the order of the admin, in one query.
     *
     * @return list<array{slug: string, name: string}>
     */
    public function liveTopics(string $locale): array
    {
        throw self::notBuilt('liveTopics()');
    }

    private static function notBuilt(string $what): LogicException
    {
        return new LogicException("ReadLiveCms: {$what} is built by group A of WP-10.");
    }

    /**
     * @param  list<string>  $kinds
     * @return array{kind: string, slug: string, locale: string, title: string, summary: string|null, blocks: list<array<string, mixed>>, seo: array{title: string|null, description: string|null}, draft: bool, live_at: CarbonImmutable, changed_at: CarbonImmutable}|null
     */
    private function one(array $kinds, string $slug, string $locale): ?array
    {
        [$sql, $bindings] = $this->liveSql($kinds, $locale);
        $rows = DB::select($sql.' AND l.slug = ? ORDER BY l.id LIMIT 1', [...$bindings, $slug]);
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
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
     * The live rows of some kinds in one language, with their live version joined. The caller adds conditions with
     * " AND ..." and its order.
     *
     * @param  list<string>  $kinds
     * @param  literal-string  $columns  of l (the entry) and v (its live version)
     * @return array{string, list<mixed>}
     */
    private function liveSql(array $kinds, string $locale, string $columns = self::FULL): array
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $marks = implode(', ', array_fill(0, count($kinds), '?'));
        $sql = <<<SQL
            SELECT {$columns}
              FROM (
                SELECT e.id, e.kind, e.slug, e.locale, e.is_legal_draft, e.sort,
                       CASE WHEN e.scheduled_for <= ?::timestamptz THEN e.scheduled_version_id
                            WHEN e.status = 'published' THEN e.published_version_id END AS live_version_id,
                       CASE WHEN e.scheduled_for <= ?::timestamptz THEN e.scheduled_for
                            WHEN e.status = 'published' THEN e.published_at END AS live_at
                  FROM cms_entries e
                 WHERE e.kind IN ({$marks}) AND e.locale = ? AND e.status <> 'archived'
              ) l
              JOIN cms_entry_versions v ON v.id = l.live_version_id AND v.entry_id = l.id
             WHERE l.live_version_id IS NOT NULL
            SQL;

        return [$sql, [$now, $now, ...$kinds, $locale]];
    }

    private static function cursor(string $liveAt, string $id): string
    {
        $text = json_encode(['t' => CarbonImmutable::parse($liveAt)->utc()->format('Y-m-d\TH:i:s.u\Z'), 'id' => $id], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }

    /** @return array{string, string} the live time and the id of the cursor */
    private static function readCursor(string $cursor): array
    {
        $text = base64_decode(strtr($cursor, '-_', '+/'), true);
        $values = is_string($text) ? json_decode($text, true) : null;
        $at = is_array($values) ? ($values['t'] ?? null) : null;
        $id = is_array($values) ? ($values['id'] ?? null) : null;
        if (! is_string($at) || ! is_string($id) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/', $at) !== 1
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $id) !== 1) {
            throw new InvalidArgumentException('This cursor does not belong to this list. Start again without it.');
        }

        return [$at, $id];
    }
}
