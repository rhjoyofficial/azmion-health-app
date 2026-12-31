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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/**
 * Sample health videos (plan-WP-10 decision 24b): 14 public Bangla ones, so the list has a second page, 3 public English
 * ones, and two that must not show: one published but private, one taken off. The clips and covers are our own drawings
 * (scripts/make-sample-videos.ps1): no person, no advice, no sound. Every video has files of its own, a source too.
 * And two of the first sample doctor, when there is one (plan-WP-23): one approved, one that waits for approval.
 *
 * The topics are CatalogueSample's and stay at a reset. The files are real objects, so a reset removes them as well, once it
 * is certain: an object that is gone does not come back with a rollback.
 */
final class VideoSample extends SamplePart
{
    private const string FOLDER = 'sample/data/videos';

    /** The doctor of the two doctor's videos (PeopleSample). */
    public const string DOCTOR = 'SAMPLE-0001';

    private const array DOCTORS_VIDEOS = [
        ['cover' => 'cover-01', 'topic' => 'sample_diabetes', 'clip' => 'clip-1', 'days_ago' => 3, 'shown' => 'approved', 'title' => 'নমুনা: একজন ডাক্তারের ভিডিও'],
        ['cover' => 'cover-02', 'topic' => 'sample_blood_pressure', 'clip' => 'clip-2', 'days_ago' => 1, 'shown' => 'waits', 'title' => 'নমুনা: অনুমোদনের অপেক্ষায় একটি ভিডিও'],
    ];

    /** The promises and the ticks of a sample carry their own wording, so nobody takes them for real ones. */
    private const string WORDING = 'sample';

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

        $doctor = DB::table('doctors')->where(['bmdc_number' => self::DOCTOR, 'is_sample' => true])->first(['id', 'user_id']);
        foreach ($doctor === null ? [] : self::DOCTORS_VIDEOS as $video) {
            if (! DB::table('health_videos')->where(['is_sample' => true, 'doctor_id' => $doctor->id, 'title' => $video['title']])->exists()) {
                DB::transaction(fn () => $this->make($tally, ['language' => 'bn', ...$video], $clips[$video['clip']], $doctor));
            }
        }
    }

    protected function remove(SampleTally $tally): void
    {
        $videos = DB::table('health_videos')->where('is_sample', true);
        // A tester may have sent films to a sample video: its pieces, its subtitles and older films go as well.
        $ofVideos = fn (string $table, string $column) => DB::table($table)->whereIn('video_id', (clone $videos)->select('id'))->whereNotNull($column)->pluck($column);
        // The own cover, and the picture out of a film that a tester sent.
        $covers = [...(clone $videos)->whereNotNull('cover_file_id')->pluck('cover_file_id'), ...(clone $videos)->whereNotNull('film_cover_file_id')->pluck('film_cover_file_id')];
        $files = collect([
            ...(clone $videos)->whereNotNull('source_file_id')->pluck('source_file_id'),
            ...$covers,
            ...(clone $videos)->whereNotNull('caption_file_id')->pluck('caption_file_id'),
            ...$ofVideos('health_video_renditions', 'file_id'),
            ...$ofVideos('health_video_statements', 'source_file_id'),
            ...$ofVideos('health_video_reviews', 'source_file_id'),
            ...DB::table('health_video_upload_pieces as p')->join('health_video_uploads as u', 'u.id', '=', 'p.upload_id')
                ->whereIn('u.video_id', (clone $videos)->select('id'))->pluck('p.file_id'),
        ])->unique()->values()->all();

        // The table refuses to delete a published video and to take off a public one with its flag still set.
        (clone $videos)->where('status', 'published')->update($this->takenOff());
        // Reports hold a video, and so do the frozen promises and reviews: their door is open while SampleRunner resets.
        foreach (['health_video_reports', 'health_video_reviews', 'health_video_statements'] as $table) {
            $this->delete($tally, $table, fn ($query) => $query->whereIn('video_id', (clone $videos)->select('id')));
        }
        // An upload holds its video while it runs, and stays when a tester has deleted the video.
        $this->delete($tally, 'health_video_uploads', fn ($query) => $query->whereIn('video_id', (clone $videos)->select('id'))
            ->orWhereIn('user_id', DB::table('users')->where('is_sample', true)->select('id')));
        $this->delete($tally, 'health_videos', fn ($query) => $query->where('is_sample', true));

        foreach (array_unique($covers) as $cover) {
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
     * One video along the way of the table: draft, processing, published (a doctor's: ready first), then what it is meant to
     * show. It says itself that nobody speaks in it, or it could not be public without subtitles.
     *
     * @param  array{cover: string, language: string, topic: string, clip: string, days_ago: int, shown: string, title: string}  $video
     * @param  array{seconds: int, standard: array{height: int, kbps: int}, low_data: array{height: int, kbps: int}}  $clip
     */
    private function make(SampleTally $tally, array $video, array $clip, ?stdClass $doctor = null): void
    {
        $topicId = DB::table('health_video_topics')->where('key', $video['topic'])->value('id');
        if (! is_string($topicId)) {
            throw new RuntimeException("The sample videos need the topic {$video['topic']}: CatalogueSample must run first.");
        }

        $id = (string) Str::uuid();
        $source = $this->clip(ObjectPath::healthVideoSource($id), "{$video['clip']}-standard.mp4");
        DB::table('health_videos')->insert([
            'id' => $id, 'publisher_type' => $doctor === null ? 'company' : 'doctor', 'doctor_id' => $doctor?->id, 'uploaded_by' => $doctor->user_id ?? SystemActor::ID,
            'topic_id' => $topicId, 'language' => $video['language'], 'has_speech' => false, 'public_allowed' => $doctor !== null,
            'title' => $video['title'], 'description' => self::DESCRIPTIONS[$video['language']], 'source_file_id' => $source->id,
            'duration_seconds' => $clip['seconds'], 'status' => 'draft', 'is_sample' => true,
        ]);
        $cover = $this->covers->handle($id, self::bytes("{$video['cover']}.png"), SystemActor::ID);
        DB::table('health_videos')->where('id', $id)->update(['cover_file_id' => $cover->id]);
        foreach (['standard', 'low_data'] as $kind) {
            DB::table('health_video_renditions')->insert([
                'video_id' => $id, 'kind' => $kind, 'status' => 'ready', 'height' => $clip[$kind]['height'], 'bitrate_kbps' => $clip[$kind]['kbps'],
                'file_id' => $this->clip(ObjectPath::healthVideoRendition($id, $kind), "{$video['clip']}-{$kind}.mp4")->id,
            ]);
        }

        $row = DB::table('health_videos')->where('id', $id);
        (clone $row)->update(['status' => 'processing']);
        if ($doctor !== null) {
            $this->sendAndDecide($tally, $id, $doctor->user_id, $source->id, $this->clock->now()->subDays($video['days_ago']), $video['shown'] === 'approved');
        } else {
            (clone $row)->update(['status' => 'published', 'published_at' => $this->clock->now()->subDays($video['days_ago'])]);
        }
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

    /** The way of a doctor's video: ready, sent with the promises, and approved or still waiting. */
    private function sendAndDecide(SampleTally $tally, string $id, string $userId, string $sourceId, CarbonImmutable $at, bool $approved): void
    {
        $row = DB::table('health_videos')->where('id', $id);
        (clone $row)->update(['status' => 'ready']);
        DB::table('health_video_statements')->insert([
            'video_id' => $id, 'user_id' => $userId, 'source_file_id' => $sourceId, 'wording_version' => self::WORDING, 'accepted_at' => $at->subHour(),
        ]);
        $tally->add('health_video_statements', 1);
        (clone $row)->update(['status' => 'in_review', 'submitted_at' => $at->subHour()]);
        if (! $approved) {
            return;
        }
        DB::table('health_video_reviews')->insert([
            'video_id' => $id, 'row_version' => self::WORDING, 'source_file_id' => $sourceId, 'reviewer_id' => SystemActor::ID, 'decision' => 'approved',
            'checks' => json_encode(['sample' => true], JSON_THROW_ON_ERROR), 'decided_at' => $at,
        ]);
        $tally->add('health_video_reviews', 1);
        (clone $row)->update(['status' => 'published', 'published_at' => $at, 'reviewed_by' => SystemActor::ID, 'reviewed_at' => $at]);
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
