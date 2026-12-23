<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleTally;
use App\Core\Time\Clock;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sample health videos (plan-WP-10 decision 24b): 14 public Bangla ones, so the list has a second page, 3 public English
 * ones, and two that must not show: one published but private, one taken off. The clips and covers are our own drawings
 * (scripts/make-sample-videos.ps1): no person, no advice, no sound. Every video has files of its own, a source too.
 *
 * The topics are CatalogueSample's and stay at a reset. The files are real objects, so a reset removes them as well, once it
 * is certain: an object that is gone does not come back with a rollback.
 */
final class VideoSample extends SamplePart
{
    private const string FOLDER = 'sample/data/videos';

    private const array DESCRIPTIONS = [
        'bn' => "নমুনা ভিডিও, শুধু পরীক্ষার জন্য।\nছবিতে দেখা যায়: এক রঙের একটি কার্ড, তার উপর “নমুনা” শব্দটি, আর নিচে বাঁ থেকে ডানে চলা একটি দাগ। কোনো শব্দ নেই।",
        'en' => "A sample video, for testing only.\nWhat is seen: a card in one colour with the word \"Sample\" on it, and a bar below that moves from left to right. There is no sound.",
    ];

    public function __construct(
        SampleMode $mode,
        Clock $clock,
        private readonly FileStore $files,
        private readonly StoreVideoCover $covers,
    ) {
        parent::__construct($mode, $clock);
    }

    protected function write(SampleTally $tally): void
    {
        $clips = self::json('clips.json');
        foreach (self::json('videos.json') as $video) {
            if (! DB::table('health_videos')->where(['is_sample' => true, 'language' => $video['language'], 'title' => $video['title']])->exists()) {
                DB::transaction(fn () => $this->make($tally, $video, $clips[$video['clip']]));
            }
        }
    }

    protected function remove(SampleTally $tally): void
    {
        $videos = DB::table('health_videos')->where('is_sample', true);
        $files = [
            ...(clone $videos)->pluck('source_file_id'),
            ...(clone $videos)->whereNotNull('cover_file_id')->pluck('cover_file_id'),
            ...DB::table('health_video_renditions')->whereIn('video_id', (clone $videos)->select('id'))->whereNotNull('file_id')->pluck('file_id'),
        ];
        $covers = (clone $videos)->whereNotNull('cover_file_id')->pluck('cover_file_id')->all();

        // The table refuses to delete a published video and to take off a public one with its flag still set.
        (clone $videos)->where('status', 'published')->update($this->takenOff());
        $this->delete($tally, 'health_videos', fn ($query) => $query->where('is_sample', true));

        foreach ($covers as $cover) {
            $files = [...$files, ...DB::table('files')->where('bucket', 'public-media')->where('object_key', 'like', "video-cover-variants/{$cover}/%")->pluck('id')];
        }
        if ($files === []) {
            return;
        }
        $tally->add('files', DB::table('files')->whereIn('id', $files)->count());
        DB::afterCommit(function () use ($files): void {
            foreach (StoredFile::query()->whereIn('id', $files)->whereNull('deleted_at')->get() as $file) {
                $this->files->delete($file, 'Sample data removed');
            }
            // The store keeps the row of a deleted object; a sample leaves none, like the pictures of WebsiteSample.
            DB::table('files')->whereIn('id', $files)->delete();
        });
    }

    /**
     * One video along the way of the table: draft, processing, published, then what it is meant to show.
     *
     * @param  array{cover: string, language: string, topic: string, clip: string, days_ago: int, shown: string, title: string}  $video
     * @param  array{seconds: int, standard: array{height: int, kbps: int}, low_data: array{height: int, kbps: int}}  $clip
     */
    private function make(SampleTally $tally, array $video, array $clip): void
    {
        $topicId = DB::table('health_video_topics')->where('key', $video['topic'])->value('id');
        if (! is_string($topicId)) {
            throw new RuntimeException("The sample videos need the topic {$video['topic']}: CatalogueSample must run first.");
        }

        $id = (string) Str::uuid();
        $source = $this->clip(ObjectPath::healthVideoSource($id), "{$video['clip']}-standard.mp4");
        DB::table('health_videos')->insert([
            'id' => $id, 'publisher_type' => 'company', 'uploaded_by' => SystemActor::ID, 'topic_id' => $topicId, 'language' => $video['language'],
            'title' => $video['title'], 'description' => self::DESCRIPTIONS[$video['language']], 'source_file_id' => $source->id,
            'duration_seconds' => $clip['seconds'], 'status' => 'draft', 'is_sample' => true,
        ]);
        $this->covers->handle($id, self::bytes("{$video['cover']}.png"), SystemActor::ID);
        foreach (['standard', 'low_data'] as $kind) {
            DB::table('health_video_renditions')->insert([
                'video_id' => $id, 'kind' => $kind, 'status' => 'ready', 'height' => $clip[$kind]['height'], 'bitrate_kbps' => $clip[$kind]['kbps'],
                'file_id' => $this->clip(ObjectPath::healthVideoRendition($id, $kind), "{$video['clip']}-{$kind}.mp4")->id,
            ]);
        }

        $row = DB::table('health_videos')->where('id', $id);
        (clone $row)->update(['status' => 'processing']);
        (clone $row)->update(['status' => 'published', 'published_at' => $this->clock->now()->subDays($video['days_ago'])]);
        match ($video['shown']) {
            'public' => (clone $row)->update(['is_public' => true]),
            'taken_off' => (clone $row)->update($this->takenOff()),
            default => null,
        };

        $tally->add('health_videos', 1);
        $tally->add('health_video_renditions', 2);
        $tally->add('files', DB::table('files')->where('object_key', 'like', "videos/{$id}/%")->count()
            + 1 + DB::table('files')->where('object_key', 'like', 'video-cover-variants/'.(clone $row)->value('cover_file_id').'/%')->count());
    }

    /** @return array<string, mixed> */
    private function takenOff(): array
    {
        return [
            'is_public' => false, 'status' => 'unpublished', 'unpublished_at' => $this->clock->now(),
            'unpublished_by' => SystemActor::ID, 'unpublish_reason' => 'Sample: taken off',
        ];
    }

    private function clip(ObjectPath $path, string $name): StoredFile
    {
        return $this->files->storeGenerated($path, self::bytes($name), HealthVideo::STREAM_MIME, createdBy: SystemActor::ID);
    }

    private static function bytes(string $name): string
    {
        $bytes = file_get_contents(database_path(self::FOLDER."/{$name}"));

        return is_string($bytes) ? $bytes : throw new RuntimeException("The sample file {$name} is missing: run scripts/make-sample-videos.ps1.");
    }

    /** @return array<array-key, mixed> */
    private static function json(string $name): array
    {
        return json_decode(self::bytes($name), true, flags: JSON_THROW_ON_ERROR);
    }
}
