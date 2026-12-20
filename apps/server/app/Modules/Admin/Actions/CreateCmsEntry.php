<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use App\Modules\Admin\Support\CmsTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "New page" and "New article" (plan-WP-09 decisions 40 and 42; AD-39, AD-40): the bn and the en entry of one slug,
 * each a draft with version 1 (the title typed for its language, no blocks), sort 0; a legal entry starts as a legal
 * draft (decision 43). The slug is never one of the 26 reserved words (one list for every kind: the website gives them
 * fixed addresses under /{locale}/). Departure E-1: one slug names one entry among the four kinds the public page
 * address reads (page, faq, legal, service), so /api/v1/cms/pages/{slug} is never ambiguous; a post has its own
 * address and may share a slug. The check and the insert run under a transaction lock on the slug, so two "New" of one
 * slug never both pass. One audit row per entry.
 */
final class CreateCmsEntry
{
    public const string SLUG_PATTERN = '/\A[a-z0-9]+(-[a-z0-9]+)*\z/';

    public const int SLUG_MAX = 80;

    /** Decision 42: 11 of WP-09 and the 15 handed over by plan-WP-10 (Interfaces 14). `home` and `services` are not here. */
    public const array RESERVED_SLUGS = [
        'admin', 'app', 'console', 'api', 'dev', 'brand', 'media', 'sign-in', 'up', 'health', 'freeze',
        'bn', 'en', 'doctors', 'faq', 'blog', 'legal', 'consent', 'sitemap', 'robots', 'help', 'contact', 'partners',
        'verify', 'videos', 'emergency',
    ];

    /** The kinds the public page address reads (decision 45); they share one slug space (E-1). */
    public const array PAGE_KINDS = ['page', 'faq', 'legal', 'service'];

    public function __construct(private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /**
     * @return array{bn: CmsEntry, en: CmsEntry}
     *
     * @throws ValidationException on `slug` (reserved or taken)
     */
    public function handle(string $kind, string $slug, string $titleBn, string $titleEn, string $userId): array
    {
        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            throw ValidationException::withMessages(['slug' => [Words::get('admin_cms.error.slug_reserved')]]);
        }

        return CmsTransaction::run(function () use ($kind, $slug, $titleBn, $titleEn, $userId): array {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['cms_slug:'.$slug]);

            $sameSpace = in_array($kind, self::PAGE_KINDS, true) ? self::PAGE_KINDS : [$kind];
            if (DB::table('cms_entries')->where('slug', $slug)->whereIn('kind', $sameSpace)->exists()) {
                throw ValidationException::withMessages(['slug' => [Words::get('admin_cms.error.slug_taken')]]);
            }

            $now = $this->clock->now();
            $entries = [];
            foreach (['bn' => $titleBn, 'en' => $titleEn] as $locale => $title) {
                $entry = CmsEntry::query()->create([
                    'kind' => $kind,
                    'slug' => $slug,
                    'locale' => $locale,
                    'status' => 'draft',
                    'is_legal_draft' => $kind === 'legal',
                ]);
                CmsEntryVersion::query()->create([
                    'entry_id' => $entry->id,
                    'version' => 1,
                    'title' => $title,
                    'summary' => null,
                    'blocks' => [],
                    'seo' => ['title' => null, 'description' => null],
                    'edited_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->audit->audit('cms.entry_created', $entry, [], [
                    'kind' => $kind, 'slug' => $slug, 'locale' => $locale, 'title' => $title, 'is_legal_draft' => $kind === 'legal',
                ]);
                $entries[$locale] = $entry;
            }

            return $entries;
        });
    }
}
