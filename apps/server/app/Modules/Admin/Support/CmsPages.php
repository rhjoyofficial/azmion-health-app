<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Content\CmsBlocks;
use App\Core\Files\Bucket;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Http\ETag;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\ShortAuditActorLabels;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Actions\SaveCmsTopic;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use App\Modules\Admin\Models\CmsTopic;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use stdClass;

/**
 * The props of the AD-39 and AD-40 pages (types/admin-pages.d.ts CmsIndexPageProps and CmsEditPageProps; plan-WP-09
 * decisions 40 to 44): the list of slugs with both languages, and the editor of one entry. And the page of the blog
 * topics (CmsTopicsPageProps, plan-WP-10 decision 22a). Times are Dhaka ISO 8601.
 */
final class CmsPages
{
    /** The kinds of each list page (AD-39 pages, AD-40 posts). */
    public const array KINDS = ['pages' => ['page', 'faq', 'legal', 'service'], 'posts' => ['post']];

    /** The newest versions the editor lists; the history page has every change. */
    public const int VERSIONS_SHOWN = 20;

    /**
     * The row version of a topic, for the whole list in one query. It is the value ETag::of() gives (CmsTopicTest holds
     * the two together): ETag reads one row at a time.
     */
    private const string TOPIC_VERSION = "'W/\"' || substr(encode(sha256(convert_to('cms_topics:' || t.id::text || ':' || "
        ."((extract(epoch FROM t.updated_at) * 1000000)::bigint)::text, 'UTF8')), 'hex'), 1, 32) || '\"' AS version";

    public function __construct(private readonly AuditActorLabels $actors, private readonly SettingsService $settings) {}

    /** @return list<string> */
    public static function kinds(string $type): array
    {
        return self::KINDS[$type] ?? self::KINDS['pages'];
    }

    /** A form rule: plain text on one line, no control character (a title, a summary, an SEO text). */
    public static function plainText(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && CmsBlocks::hasControlCharacter($value)) {
            $fail(Words::get('admin_cms.error.block.control_character'));
        }
    }

    public static function editUrl(string $entryId): string
    {
        return PublicUrl::to('/admin/cms/entries/'.$entryId);
    }

    /**
     * CmsIndexPageProps: one row per slug (the bn row stands for it), both languages in it.
     *
     * @return array<string, mixed>
     */
    public function index(Request $request, string $type): array
    {
        $kinds = self::kinds($type);
        $query = CmsEntry::query()->visibleTo($request->user())->whereIn('kind', $kinds)->where('locale', 'bn')
            ->orderBy('sort')->orderBy('slug');

        $page = ListQuery::from($request)
            ->filters([
                'kind' => function (Builder $q, string $kind) use ($kinds): void {
                    if (! in_array($kind, $kinds, true)) {
                        throw InvalidListQuery::filter('kind', 'This list has no kind "'.$kind.'".');
                    }
                    $q->where('kind', $kind);
                },
                'status' => fn (Builder $q, string $status) => $q->whereExists(fn ($s) => $s->from('cms_entries as s')
                    ->whereColumn('s.kind', 'cms_entries.kind')->whereColumn('s.slug', 'cms_entries.slug')->where('s.status', $status)),
                'q' => function (Builder $q, string $words): void {
                    $like = '%'.addcslashes($words, '%_\\').'%';
                    $q->where(fn (Builder $w) => $w->where('slug', 'ilike', $like)->orWhereExists(fn ($s) => $s->from('cms_entries as s')
                        ->join('cms_entry_versions as v', 'v.entry_id', '=', 's.id')
                        ->whereColumn('s.kind', 'cms_entries.kind')->whereColumn('s.slug', 'cms_entries.slug')
                        ->whereRaw('v.version = (SELECT max(n.version) FROM cms_entry_versions n WHERE n.entry_id = s.id)')
                        ->where('v.title', 'ilike', $like)));
                },
            ])
            ->defaultSort('sort')
            ->pages($query);

        /** @var list<CmsEntry> $rows */
        $rows = $page->data;
        $siblings = CmsEntry::query()->where('locale', 'en')->whereIn('kind', $kinds)
            ->whereIn('slug', array_map(fn (CmsEntry $e): string => $e->slug, $rows))
            ->get()->keyBy(fn (CmsEntry $e): string => $e->kind.'/'.$e->slug);
        $titles = $this->newestTitles([...array_map(fn (CmsEntry $e): string => $e->id, $rows), ...$siblings->pluck('id')->map(fn (mixed $id): string => (string) $id)->values()->all()]);
        $cell = fn (CmsEntry $e): array => [
            'entryId' => $e->id,
            'status' => $e->status,
            'title' => $titles[$e->id] ?? '',
            'isLegalDraft' => $e->is_legal_draft,
            'scheduledFor' => self::dhaka($e->scheduled_for),
            'editUrl' => self::editUrl($e->id),
        ];

        $filters = $request->query('filter');
        $filter = fn (string $name): ?string => is_array($filters) && is_string($filters[$name] ?? null) ? $filters[$name] : null;

        return [
            'type' => $type,
            'entries' => $page->through(fn (CmsEntry $e): array => [
                'slug' => $e->slug,
                'kind' => $e->kind,
                'sort' => $e->sort,
                'bn' => $cell($e),
                'en' => ($en = $siblings->get($e->kind.'/'.$e->slug)) === null ? null : $cell($en),
            ])->toArray(),
            'kinds' => $kinds,
            'filters' => ['kind' => $filter('kind'), 'status' => $filter('status'), 'q' => $filter('q')],
            'actions' => ['create' => PublicUrl::to('/admin/cms/'.$type)],
        ];
    }

    /**
     * CmsEditPageProps of one entry.
     *
     * @return array<string, mixed>
     */
    public function edit(CmsEntry $entry, User $user): array
    {
        $versions = CmsEntryVersion::query()->where('entry_id', $entry->id)->orderByDesc('version')->limit(self::VERSIONS_SHOWN)->get();
        $newest = $versions->first();
        $number = fn (?string $id): ?int => $id === null ? null
            : ($versions->firstWhere('id', $id)->version ?? CmsEntryVersion::query()->whereKey($id)->value('version'));
        $sibling = CmsEntry::query()->where('kind', $entry->kind)->where('slug', $entry->slug)->where('id', '<>', $entry->id)->first();
        $editors = $this->editors($versions->pluck('edited_by')->map(fn (mixed $id): string => (string) $id)->values()->all());
        $isLegal = $entry->kind === 'legal';
        $mayFinal = $isLegal && Gate::forUser($user)->allows('settings.edit');
        $base = '/admin/cms/entries/'.$entry->id;
        $seo = is_array($newest?->seo) ? $newest->seo : [];
        $blocks = is_array($newest?->blocks) ? $newest->blocks : [];
        $live = self::liveImageIds($blocks);

        return [
            'entry' => [
                'id' => $entry->id,
                'kind' => $entry->kind,
                'slug' => $entry->slug,
                'locale' => $entry->locale,
                'status' => $entry->status,
                'isLegalDraft' => $entry->is_legal_draft,
                'sort' => $entry->sort,
                'version' => (string) ETag::of('cms_entries', $entry->id),
                'publishedVersionNo' => $entry->status === 'published' ? $number($entry->published_version_id) : null,
                'scheduledVersionNo' => $number($entry->scheduled_version_id),
                'scheduledFor' => self::dhaka($entry->scheduled_for),
            ],
            'sibling' => $sibling === null ? null : ['locale' => $sibling->locale, 'entryId' => $sibling->id, 'editUrl' => self::editUrl($sibling->id)],
            'draft' => [
                'versionNo' => (int) $newest?->version,
                'title' => (string) $newest?->title,
                'summary' => $newest?->summary,
                'blocks' => self::withDisplayLinks($blocks, $live),
                'seo' => [
                    'title' => is_string($seo['title'] ?? null) ? $seo['title'] : null,
                    'description' => is_string($seo['description'] ?? null) ? $seo['description'] : null,
                ],
            ],
            'versions' => $versions->map(fn (CmsEntryVersion $v): array => [
                'id' => $v->id,
                'versionNo' => $v->version,
                'editedBy' => $editors[strtolower((string) $v->edited_by)] ?? ShortAuditActorLabels::short((string) $v->edited_by),
                'createdAt' => self::dhaka($v->created_at),
                'isPublished' => $entry->status === 'published' && $v->id === $entry->published_version_id,
                'isScheduled' => $v->id === $entry->scheduled_version_id,
                'restoreUrl' => PublicUrl::to($base.'/restore/'.$v->id),
            ])->values()->all(),
            'canPublishAsFinal' => $mayFinal,
            'canClearLegalDraft' => $mayFinal,
            'imageDeleteUrls' => self::deleteLinks($blocks, $live),
            'topics' => $entry->kind === 'post' ? $this->entryTopics($entry->id) : null,
            'actions' => [
                'saveVersion' => PublicUrl::to($base.'/versions'),
                'publish' => PublicUrl::to($base.'/publish'),
                'unpublish' => PublicUrl::to($base.'/unpublish'),
                'legalDraft' => $isLegal ? PublicUrl::to($base.'/legal-draft') : null,
                'order' => PublicUrl::to($base.'/order'),
                'uploadImage' => PublicUrl::to('/admin/cms/images'),
                'history' => PublicUrl::to($base.'/history'),
                'back' => PublicUrl::to('/admin/cms/'.($entry->kind === 'post' ? 'posts' : 'pages')),
            ],
        ];
    }

    /**
     * CmsTopicsPageProps: every topic by order, then slug, with the number of posts that use it. A post has a bn and an en
     * row, so posts are counted by slug. One query, whatever the number of topics, and no pages: SaveCmsTopic stops at 100.
     *
     * @return array<string, mixed>
     */
    public function topics(?User $user): array
    {
        $rows = CmsTopic::query()->visibleTo($user)->from('cms_topics as t')
            ->select(['t.id', 't.slug', 't.name_bn', 't.name_en', 't.sort', 't.is_active'])
            ->selectRaw(self::TOPIC_VERSION)
            ->selectRaw('(SELECT count(DISTINCT e.slug) FROM cms_entry_topics l JOIN cms_entries e ON e.id = l.entry_id WHERE l.topic_id = t.id) AS posts')
            ->orderBy('t.sort')->orderBy('t.slug')
            ->get();
        $base = '/admin/cms/topics';

        return [
            'topics' => [
                'data' => $rows->map(fn (CmsTopic $topic): array => [
                    'id' => $topic->id,
                    'slug' => $topic->slug,
                    'nameBn' => $topic->name_bn,
                    'nameEn' => $topic->name_en,
                    'sort' => $topic->sort,
                    'isActive' => $topic->is_active,
                    'posts' => (int) $topic->getAttribute('posts'),
                    'version' => (string) $topic->getAttribute('version'),
                    'updateUrl' => PublicUrl::to($base.'/'.$topic->id),
                    'deleteUrl' => PublicUrl::to($base.'/'.$topic->id),
                ])->values()->all(),
                'meta' => ['limit' => SaveCmsTopic::MAX_TOPICS, 'has_more' => false, 'next_cursor' => null],
                'links' => ['next' => null],
            ],
            'actions' => ['create' => PublicUrl::to($base)],
        ];
    }

    /**
     * CmsEntryTopics: the topics of a post in the editor's order, and every topic there is to pick from, switched-off ones
     * too (they may be on a post). One query. The list belongs to the row version sent as `entry.version`.
     *
     * @return array<string, mixed>
     */
    private function entryTopics(string $entryId): array
    {
        $topics = DB::table('cms_topics as t')
            ->leftJoin('cms_entry_topics as l', fn (JoinClause $join) => $join->on('l.topic_id', '=', 't.id')->where('l.entry_id', $entryId))
            ->orderBy('t.sort')->orderBy('t.slug')
            ->get(['t.id', 't.name_bn', 't.name_en', 't.is_active', 'l.position']);

        return [
            'chosen' => $topics->whereNotNull('position')->sortBy('position')->pluck('id')->map(fn (mixed $id): string => (string) $id)->values()->all(),
            'options' => $topics->map(fn (stdClass $topic): array => [
                'id' => (string) $topic->id,
                'nameBn' => (string) $topic->name_bn,
                'nameEn' => (string) $topic->name_en,
                'isActive' => (bool) $topic->is_active,
            ])->all(),
            'max' => $this->settings->int('site.post_topics_max'),
            'saveUrl' => PublicUrl::to('/admin/cms/entries/'.$entryId.'/topics'),
            'listUrl' => PublicUrl::to('/admin/cms/topics'),
        ];
    }

    /**
     * Stored blocks with the display link of each picture next to its id (CmsBlock image in admin-pages.d.ts); `url`
     * is null for a picture taken back, so the page shows a placeholder and never a broken picture (step 4).
     *
     * @param  array<int, mixed>  $blocks
     * @param  list<string>|null  $liveIds  the live pictures among them (liveImageIds); looked up when null
     * @return list<mixed>
     */
    public static function withDisplayLinks(array $blocks, ?array $liveIds = null): array
    {
        $liveIds ??= self::liveImageIds($blocks);

        return array_values(array_map(
            fn (mixed $block): mixed => is_array($block) && ($block['type'] ?? null) === 'image' && is_string($block['fileId'] ?? null)
                ? [...$block, 'url' => in_array(strtolower($block['fileId']), $liveIds, true) ? PublicUrl::to('/media/'.$block['fileId']) : null]
                : $block,
            $blocks,
        ));
    }

    /**
     * The DELETE { reason } link of each live picture the blocks name, keyed by the file id as the block writes it
     * (CmsEditPageProps.imageDeleteUrls, step 4 F-C2). A picture taken back has none.
     *
     * @param  array<int, mixed>  $blocks
     * @param  list<string>  $liveIds
     * @return array<string, string>
     */
    private static function deleteLinks(array $blocks, array $liveIds): array
    {
        $links = [];
        foreach ($blocks as $block) {
            $fileId = is_array($block) && ($block['type'] ?? null) === 'image' ? ($block['fileId'] ?? null) : null;
            if (is_string($fileId) && in_array(strtolower($fileId), $liveIds, true)) {
                $links[$fileId] = PublicUrl::to('/admin/cms/images/'.$fileId);
            }
        }

        return $links;
    }

    /**
     * The pictures among the blocks that are still live CMS originals, lower-case ids: LiveCmsImage's rule (a files
     * row not deleted, in public-media, whose key is exactly cms/images/{its own id}) for every picture in one query.
     *
     * @param  array<int, mixed>  $blocks
     * @return list<string>
     */
    private static function liveImageIds(array $blocks): array
    {
        $ids = [];
        foreach ($blocks as $block) {
            $fileId = is_array($block) && ($block['type'] ?? null) === 'image' ? ($block['fileId'] ?? null) : null;
            if (is_string($fileId) && Str::isUuid($fileId)) {
                $ids[strtolower($fileId)] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        // The date does not take part in this key; any moment builds the same one (the Clock, the one time source).
        $now = app(Clock::class)->now();

        return array_values(StoredFile::query()
            ->whereIn('id', array_keys($ids))
            ->where('bucket', Bucket::PublicMedia->value)
            ->whereNull('deleted_at')
            ->get(['id', 'object_key'])
            ->filter(fn (StoredFile $file): bool => $file->object_key === ObjectPath::cmsImage()->key($file->id, $now))
            ->map(fn (StoredFile $file): string => strtolower($file->id))
            ->all());
    }

    private static function dhaka(?CarbonInterface $moment): ?string
    {
        return $moment === null ? null : DhakaTime::toDhaka($moment)->toIso8601String();
    }

    /**
     * The title of the newest version of each entry, in one query.
     *
     * @param  list<string>  $entryIds
     * @return array<string, string>
     */
    private function newestTitles(array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        return DB::table('cms_entry_versions as v')
            ->whereIn('v.entry_id', $entryIds)
            ->whereRaw('v.version = (SELECT max(n.version) FROM cms_entry_versions n WHERE n.entry_id = v.entry_id)')
            ->pluck('v.title', 'v.entry_id')
            ->map(fn (mixed $title): string => (string) $title)
            ->all();
    }

    /**
     * @param  array<array-key, string>  $userIds
     * @return array<string, string> lower-case user id => the label the history pages use
     */
    private function editors(array $userIds): array
    {
        $ids = array_values(array_unique(array_map(strtolower(...), $userIds)));
        if ($ids === []) {
            return [];
        }
        $labels = $this->actors->labels(array_map(fn (string $id): array => ['user_id' => $id, 'role' => null], $ids));
        $named = [];
        foreach ($ids as $i => $id) {
            $named[$id] = $labels[$i] ?? ShortAuditActorLabels::short($id);
        }

        return $named;
    }
}
