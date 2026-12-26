<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Sample\SampleTally;
use App\Core\Time\TestClock;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Education\Models\HealthVideo;
use Database\Factories\Education\HealthVideoFactory;
use Database\Sample\CatalogueSample;
use Database\Sample\VideoSample;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * The two videos of a sample doctor (plan-WP-23, "Sample videos"): one approved, one that waits, with their promises and the
 * review; and a reset that takes them away through the door of the frozen tables, with whatever a tester added.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(DatabaseSeeder::class);
    app(CatalogueSample::class)->seed(new SampleTally);
    $this->doctor = Doctor::factory()->create(['bmdc_number' => VideoSample::DOCTOR, 'is_sample' => true]);
});

afterEach(function (): void {
    Videos::removeObjects();
});

function doctorVideoSampleSeed(): array
{
    $tally = new SampleTally;
    app(VideoSample::class)->seed($tally);

    return $tally->counts();
}

/** As SampleRunner does it: the door of the frozen tables is open inside its transaction. */
function doctorVideoSampleReset(string $door = 'on'): void
{
    DB::transaction(function () use ($door): void {
        DB::select("SELECT set_config('dorodi.sample_reset', ?, true)", [$door]);
        app(VideoSample::class)->reset(new SampleTally);
    });
}

it('gives the first sample doctor an approved video and one that waits, once', function (): void {
    $counts = doctorVideoSampleSeed();
    $videos = HealthVideo::query()->where('doctor_id', $this->doctor->id)->get()->keyBy('status');

    expect($counts)->toMatchArray(['health_videos' => 21, 'health_video_statements' => 2, 'health_video_reviews' => 1])
        ->and($videos->keys()->sort()->values()->all())->toBe(['in_review', 'published'])
        ->and($videos->every(fn (HealthVideo $video): bool => $video->is_sample && ! $video->is_public && ! $video->has_speech
            && $video->public_allowed && $video->uploaded_by === $this->doctor->user_id && str_starts_with($video->title, 'নমুনা: ')))->toBeTrue()
        ->and($videos['published']->reviewed_at)->not->toBeNull()
        ->and($videos['in_review']->submitted_at)->not->toBeNull()
        ->and(doctorVideoSampleSeed())->toBe([]);
});

it('takes them away at a reset with what a tester added, and only while the door is open', function (): void {
    doctorVideoSampleSeed();
    $video = HealthVideo::query()->where('doctor_id', $this->doctor->id)->where('status', 'in_review')->sole();
    DB::table('health_video_reports')->insert(['video_id' => $video->id, 'reporter_user_id' => $video->uploaded_by, 'reason' => 'other', 'status' => 'open']);
    $draft = HealthVideo::factory()->create(['is_sample' => true, 'doctor_id' => $this->doctor->id, 'uploaded_by' => $this->doctor->user_id, 'topic_id' => $video->topic_id, 'source_file_id' => null]);
    $upload = DB::table('health_video_uploads')->insertGetId(['video_id' => $draft->id, 'user_id' => $draft->uploaded_by, 'size_bytes' => 10, 'piece_bytes' => 10, 'pieces' => 1, 'status' => 'open', 'expires_at' => now()->addDay()]);
    $piece = HealthVideoFactory::sampleFileId();
    DB::insert("INSERT INTO health_video_upload_pieces (upload_id, number, file_id, size_bytes, sha256) VALUES (?, 1, ?, 10, sha256('x'))", [$upload, $piece]);

    // A film the tester sent to a video that is deleted by now.
    DB::table('health_video_uploads')->insert(['video_id' => null, 'user_id' => $draft->uploaded_by, 'size_bytes' => 10, 'piece_bytes' => 10, 'pieces' => 1, 'status' => 'ended', 'expires_at' => now()]);

    expect(fn () => doctorVideoSampleReset(''))->toThrow(Exception::class, 'append-only table health_video_reviews')
        ->and(HealthVideo::query()->where('doctor_id', $this->doctor->id)->count())->toBe(3);

    doctorVideoSampleReset();

    expect(HealthVideo::query()->count())->toBe(0)
        ->and(DB::table('health_video_uploads')->count())->toBe(0)
        ->and(DB::table('health_video_statements')->count())->toBe(0)
        ->and(DB::table('health_video_reviews')->count())->toBe(0)
        ->and(StoredFile::query()->whereIn('bucket', ['health-videos', 'public-media'])->whereNull('deleted_at')->count())->toBe(0)
        ->and(StoredFile::query()->whereKey($piece)->exists())->toBeFalse()
        ->and(Doctor::query()->whereKey($this->doctor->id)->exists())->toBeTrue();
});
