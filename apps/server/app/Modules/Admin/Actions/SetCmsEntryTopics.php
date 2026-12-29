<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsTopic;
use App\Modules\Admin\Support\CmsTransaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The topics of a blog post, in the editor's order (plan-WP-10 decision 22a), written like SetCmsEntryOrder: the topics
 * belong to the post, not to a version, so one save writes the same list on the bn and the en row of the slug and the
 * website shows it at once. The rows are locked in id order first (two saves from the two language rows wait for each
 * other, never deadlock); the row version of the row the page showed is checked; each row gets a new one, so the save
 * that came second is stale from whichever language it came. One audit row, on the row the page showed.
 *
 * A switched-off topic may be on a post: only the public reader looks at `is_active`. A topic that was deleted before or
 * during the save is topic_gone: the look here finds the first, the foreign key the second (caught outside the
 * transaction, because a failed statement ends its transaction).
 */
final class SetCmsEntryTopics
{
    /** The foreign key from a link to its topic, in the words of the database. */
    public const string TOPIC_KEY = 'cms_entry_topics_topic_id_foreign';

    public function __construct(private readonly AuditLogger $audit, private readonly SettingsService $settings) {}

    /**
     * @param  list<string>  $topicIds  lower-case ids, none twice (SetCmsEntryTopicsRequest)
     *
     * @throws CmsRefused topic_gone
     * @throws StaleWrite
     * @throws ValidationException on `topics` (more than site.post_topics_max)
     * @throws ModelNotFoundException<CmsEntry> when the entry is no post
     */
    public function handle(string $entryId, array $topicIds, ?string $version): void
    {
        try {
            CmsTransaction::run(fn () => $this->write($entryId, $topicIds, $version));
        } catch (QueryException $e) {
            throw (string) $e->getCode() === '23503' && str_contains($e->getMessage(), self::TOPIC_KEY) ? CmsRefused::topicGone() : $e;
        }
    }

    /** @param  list<string>  $topicIds */
    private function write(string $entryId, array $topicIds, ?string $version): void
    {
        $shown = CmsEntry::query()->where('kind', 'post')->findOrFail($entryId);
        $rows = DB::table('cms_entries')
            ->where('kind', $shown->kind)
            ->where('slug', $shown->slug)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        ETag::check('cms_entries', $shown->id, $version);

        $stored = $this->settings->fresh('site.post_topics_max');
        $max = is_int($stored) ? $stored : 0;
        if (count($topicIds) > $max) {
            throw ValidationException::withMessages(['topics' => [Words::get('admin_cms.topics.too_many', ['max' => $max])]]);
        }
        $slugs = CmsTopic::query()->whereIn('id', $topicIds)->pluck('slug', 'id')->all();
        if (count($slugs) !== count($topicIds)) {
            throw CmsRefused::topicGone();
        }
        $before = DB::table('cms_entry_topics as l')
            ->join('cms_topics as t', 't.id', '=', 'l.topic_id')
            ->where('l.entry_id', $shown->id)
            ->orderBy('l.position')
            ->pluck('t.slug')
            ->all();

        DB::table('cms_entry_topics')->whereIn('entry_id', $rows)->delete();
        $links = [];
        foreach ($rows as $row) {
            foreach ($topicIds as $i => $topicId) {
                $links[] = ['entry_id' => $row, 'topic_id' => $topicId, 'position' => $i + 1];
            }
        }
        DB::table('cms_entry_topics')->insert($links);
        foreach ($rows as $row) {
            ETag::touch('cms_entries', $row);
        }

        $this->audit->audit('cms.topics_set', $shown, ['topics' => $before], [
            'topics' => array_map(fn (string $id): string => (string) $slugs[$id], $topicIds),
            'rows' => count($rows),
        ]);
    }
}
