<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Content\CmsBlocks;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleTally;
use App\Core\Time\Clock;
use App\Modules\Admin\Actions\CmsImageCopies;
use App\Modules\Admin\Actions\LiveCmsImage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What WP-10 adds to the sample set (plan-WP-10 decision 25), after AdminSample: a public website that is not empty. The
 * pages `home`, `how-it-works`, `for-doctors` and `perks`, four services, two more FAQ topics, the legal drafts `privacy`
 * and `refund`, one photo for the home page, and two blog topics put on the two sample posts of AdminSample (whose
 * entries stay as they are). The words are in data/website/content.php, Bangla and English.
 *
 * Repeatable like AdminSample: by natural key (the entry's kind + slug + language, the topic's slug, the content of the
 * photo), and shown once, so a later seed leaves what an editor changed. The photo is stored with its small copies, like an
 * upload.
 *
 * A reset removes in this order: every link to the two sample topics, whoever made it (a topic in use cannot go), the
 * topics, the entries, the photo with its copies. A post that is not sample data stays and only loses the link.
 */
final class WebsiteSample extends SamplePart
{
    private const string PHOTO = 'hero.jpg';

    public function __construct(SampleMode $mode, Clock $clock, private readonly FileStore $files, private readonly CmsImageCopies $copies)
    {
        parent::__construct($mode, $clock);
    }

    protected function write(SampleTally $tally): void
    {
        $content = self::content();
        $photo = $this->photo($tally);
        foreach ($content['entries'] as [$kind, $slug, $sort, $texts]) {
            foreach ($texts as $locale => [$title, $summary, $blocks]) {
                $this->entry($tally, $kind, $slug, $sort, $locale, $title, $summary, self::withPhoto($blocks, $photo));
            }
        }

        foreach ($content['topics'] as $slug => [$bangla, $english, $sort]) {
            $this->ensure($tally, 'cms_topics', ['slug' => $slug], ['name_bn' => $bangla, 'name_en' => $english, 'sort' => $sort]);
        }
        foreach ($content['post_topics'] as $post => $topics) {
            $this->putTopics($tally, $post, $topics);
        }
    }

    protected function remove(SampleTally $tally): void
    {
        $content = self::content();
        $topics = DB::table('cms_topics')->whereIn('slug', array_keys($content['topics']))->pluck('id')->all();
        $this->delete($tally, 'cms_entry_topics', fn (Builder $q) => $q->whereIn('topic_id', $topics));
        $this->delete($tally, 'cms_topics', fn (Builder $q) => $q->whereIn('id', $topics));

        foreach ($content['entries'] as [$kind, $slug]) {
            $this->delete($tally, 'cms_entries', fn (Builder $q) => $q->where('kind', $kind)->where('slug', $slug));
        }

        foreach ($this->photos()->get() as $photo) {
            $own = StoredFile::query()->where('bucket', $photo->bucket)
                ->where(fn ($q) => $q->whereKey($photo->id)->orWhere('object_key', 'like', "cms-variants/{$photo->id}/%"))->get();
            foreach ($own as $file) {
                $this->files->delete($file, 'Sample data removed');
            }
            $this->delete($tally, 'files', fn (Builder $q) => $q->whereIn('id', $own->modelKeys()));
        }
    }

    /** @param  list<array<string, mixed>>  $blocks */
    private function entry(SampleTally $tally, string $kind, string $slug, int $sort, string $locale, string $title, ?string $summary, array $blocks): void
    {
        $entryId = $this->ensure($tally, 'cms_entries', ['kind' => $kind, 'slug' => $slug, 'locale' => $locale], [
            'status' => 'draft', 'is_legal_draft' => $kind === 'legal', 'sort' => $sort,
        ]);
        $versionId = $this->ensure($tally, 'cms_entry_versions', ['entry_id' => $entryId, 'version' => 1], [
            'title' => $title,
            'summary' => $summary,
            'blocks' => json_encode(CmsBlocks::validate($blocks, fn (string $id): bool => LiveCmsImage::find($id) !== null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'seo' => json_encode(['title' => null, 'description' => null], JSON_THROW_ON_ERROR),
            'edited_by' => SystemActor::ID,
        ]);

        // Shown once: a later seed leaves an entry as it finds it (an editor may have changed it since).
        $row = DB::table('cms_entries')->where('id', $entryId)->first(['status', 'scheduled_for']);
        if ($row !== null && $row->status === 'draft' && $row->scheduled_for === null) {
            DB::table('cms_entries')->where('id', $entryId)->update([
                'status' => 'published', 'published_version_id' => $versionId, 'published_at' => $this->clock->now()->format('Y-m-d H:i:s.uP'),
            ]);
        }
    }

    /**
     * Both languages of a post carry the same topics (decision 22a). A post an editor gave topics keeps them.
     *
     * @param  list<string>  $slugs  in the order of the editor
     */
    private function putTopics(SampleTally $tally, string $post, array $slugs): void
    {
        $entries = DB::table('cms_entries')->where('kind', 'post')->where('slug', $post)->pluck('id')->all();
        if (DB::table('cms_entry_topics')->whereIn('entry_id', $entries)->exists()) {
            return;
        }
        foreach ($entries as $entryId) {
            foreach ($slugs as $index => $slug) {
                $topicId = DB::table('cms_topics')->where('slug', $slug)->value('id');
                $this->ensureKeyed($tally, 'cms_entry_topics', ['entry_id' => $entryId, 'topic_id' => $topicId], ['position' => $index + 1]);
            }
        }
    }

    /** The file id of the live sample photo, stored when it is not there, with the small copies it still misses. */
    private function photo(SampleTally $tally): string
    {
        $photo = $this->photos()->whereNull('deleted_at')->first();
        if (! $photo instanceof StoredFile) {
            $photo = $this->files->storeGenerated(ObjectPath::cmsImage(), self::photoBytes(), 'image/jpeg', createdBy: SystemActor::ID);
            $tally->add('files', 1);
        }
        $copies = $this->copies->make($photo->id);
        if ($copies > 0) {
            $tally->add('files', $copies);
        }

        return $photo->id;
    }

    /**
     * Every stored original with exactly the content of the sample photo.
     *
     * @return \Illuminate\Database\Eloquent\Builder<StoredFile>
     */
    private function photos(): \Illuminate\Database\Eloquent\Builder
    {
        return StoredFile::query()->where('bucket', ObjectPath::cmsImage()->bucket)->where('object_key', 'like', 'cms/images/%')
            ->whereRaw('sha256 = decode(?, ?)', [hash('sha256', self::photoBytes()), 'hex']);
    }

    private static function photoBytes(): string
    {
        $bytes = file_get_contents(__DIR__.'/data/website/'.self::PHOTO);

        return $bytes === false ? throw new RuntimeException('WebsiteSample: the sample photo is missing.') : $bytes;
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    private static function withPhoto(array $blocks, string $fileId): array
    {
        return array_map(fn (array $block): array => ($block['fileId'] ?? null) === 'HERO' ? [...$block, 'fileId' => $fileId] : $block, $blocks);
    }

    /** @return array{topics: array<string, array{string, string, int}>, post_topics: array<string, list<string>>, entries: list<array{string, string, int, array<string, array{string, string|null, list<array<string, mixed>>}>}>} */
    private static function content(): array
    {
        /** @var array{topics: array<string, array{string, string, int}>, post_topics: array<string, list<string>>, entries: list<array{string, string, int, array<string, array{string, string|null, list<array<string, mixed>>}>}>} */
        return require __DIR__.'/data/website/content.php';
    }
}
