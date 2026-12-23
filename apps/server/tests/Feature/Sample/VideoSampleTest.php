<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleModeRefusal;
use App\Core\Sample\SampleTally;
use App\Core\Time\TestClock;
use App\Modules\Education\Actions\ReadPublicVideos;
use Database\Sample\CatalogueSample;
use Database\Sample\VideoSample;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * The sample health videos (plan-WP-10 decision 24b): enough to see both pages working, clearly sample, two that must not
 * show, and nothing left behind after a reset. The part is run alone here, after the catalogue that makes its topics.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(DatabaseSeeder::class);
    app(CatalogueSample::class)->seed(new SampleTally);
});

afterEach(function (): void {
    Videos::removeObjects();
});

/** @return array<string, int> what the seed wrote */
function videoSampleSeed(): array
{
    $tally = new SampleTally;
    app(VideoSample::class)->seed($tally);

    return $tally->counts();
}

/** @return array<string, int> what the reset removed */
function videoSampleReset(): array
{
    $tally = new SampleTally;
    app(VideoSample::class)->reset($tally);

    return $tally->counts();
}

function videoSampleLiveFiles(): int
{
    return DB::table('files')->whereNull('deleted_at')->whereIn('bucket', ['health-videos', 'public-media'])->count();
}

it('seeds 14 Bangla and 3 English videos that play, with a cover each, and two that do not show', function (): void {
    expect(videoSampleSeed())->toBe(['files' => 19 * 6, 'health_video_renditions' => 38, 'health_videos' => 19]);

    $reader = app(ReadPublicVideos::class);
    $bangla = $reader->list('bn', null, null, null, 50)['videos'];
    $english = $reader->list('en', null, null, null, 50)['videos'];
    $hidden = DB::table('health_videos')->where('is_public', false)->orderBy('status')->pluck('status')->all();

    expect($bangla)->toHaveCount(14)
        ->and($english)->toHaveCount(3)
        ->and($hidden)->toBe(['published', 'unpublished'])
        // A second page of the list exists.
        ->and($reader->list('bn', null, null, null, 12)['older'])->not->toBeNull()
        ->and($reader->topics('bn'))->toHaveCount(4)
        ->and(array_unique(array_column([...$bangla, ...$english], 'seconds')))->toEqualCanonicalizing([20, 45, 90, 185])
        ->and(array_unique(array_column($bangla, 'publishedOn')))->toHaveCount(14);

    foreach ([...$bangla, ...$english] as $card) {
        $language = in_array($card, $bangla, true) ? 'bn' : 'en';
        $video = $reader->find($card['id'], $language);
        expect($card['title'])->toStartWith($language === 'bn' ? 'নমুনা: ' : 'Sample: ')
            ->and(array_column($card['cover'], 'width'))->toBe([480, 960])
            ->and((string) $video['description'])->not->toBe('')
            ->and($video['files']['low_data']['bytes'])->toBeLessThan($video['files']['standard']['bytes']);
    }

    // Each video has files of its own, each its measured numbers, and a source that a guest never gets.
    $renditions = DB::table('health_video_renditions')->get();
    $sources = DB::table('health_videos')->pluck('source_file_id');
    expect($renditions->pluck('file_id')->unique())->toHaveCount(38)
        ->and($sources->unique())->toHaveCount(19)
        ->and($renditions->pluck('height')->unique()->all())->toEqualCanonicalizing([720, 360])
        ->and($renditions->every(fn (object $row): bool => $row->bitrate_kbps > 0 && $row->bitrate_kbps < 2500))->toBeTrue()
        ->and($reader->playable((string) $sources[0]))->toBeFalse()
        ->and(DB::table('health_videos')->where('is_sample', false)->count())->toBe(0)
        ->and(DB::table('health_videos')->pluck('uploaded_by')->unique()->all())->toBe([SystemActor::ID])
        // A public address tells nobody when it was made.
        ->and(DB::table('health_videos')->pluck('id')->every(fn (string $id): bool => $id[14] === '4'))->toBeTrue();

    // What is stored is the clip itself.
    $file = StoredFile::query()->findOrFail($renditions->where('kind', 'standard')->first()->file_id);
    expect(substr(app(FileStore::class)->read($file), 4, 4))->toBe('ftyp');
});

it('adds nothing at a second seed and touches nothing a tester changed', function (): void {
    videoSampleSeed();
    $files = videoSampleLiveFiles();
    $changed = (string) DB::table('health_videos')->where('is_public', true)->orderBy('title')->value('id');
    DB::table('health_videos')->where('id', $changed)->update(['is_public' => false]);

    expect(videoSampleSeed())->toBe([])
        ->and(videoSampleLiveFiles())->toBe($files)
        ->and(DB::table('health_videos')->where('id', $changed)->value('is_public'))->toBeFalse();
});

it('takes everything away at a reset, rows and objects, and nothing else; then seeds again', function (): void {
    $real = Videos::public(['is_sample' => false, 'topic_id' => Videos::topic('real')->id]);
    $before = videoSampleLiveFiles();
    videoSampleSeed();
    expect(videoSampleReset())->toBe(['files' => 19 * 6, 'health_videos' => 19])
        ->and(DB::table('health_videos')->pluck('id')->all())->toBe([$real->id])
        ->and(DB::table('health_video_renditions')->where('video_id', '<>', $real->id)->count())->toBe(0)
        ->and(videoSampleLiveFiles())->toBe($before)
        ->and(DB::table('health_video_topics')->where('key', 'like', 'sample_%')->count())->toBe(6)
        ->and(app(ReadPublicVideos::class)->find($real->id, 'bn'))->not->toBeNull();

    expect(videoSampleReset())->toBe([])
        ->and(videoSampleSeed()['health_videos'])->toBe(19);
});

it('leaves the objects of a reset that fails further on, so the videos that come back still play', function (): void {
    videoSampleSeed();
    $video = app(ReadPublicVideos::class)->list('bn', null, null, null, 1)['videos'][0]['id'];
    $files = app(ReadPublicVideos::class)->find($video, 'bn')['files'];

    expect(fn () => DB::transaction(function (): void {
        videoSampleReset();
        throw new RuntimeException('planted: a later part of the reset fails');
    }))->toThrow(RuntimeException::class, 'planted');

    expect(app(ReadPublicVideos::class)->find($video, 'bn'))->not->toBeNull();
    foreach ($files as $file) {
        expect(substr(app(FileStore::class)->read(StoredFile::query()->findOrFail($file['id'])), 4, 4))->toBe('ftyp');
    }
});

it('takes the objects away as soon as the reset is certain', function (): void {
    videoSampleSeed();
    $files = StoredFile::query()->whereIn('bucket', ['health-videos', 'public-media'])->get();
    DB::transaction(fn (): array => videoSampleReset());

    $left = $files->filter(fn (StoredFile $file): bool => Storage::build(['bucket' => $file->bucket->s3Name()] + config('filesystems.disks.s3'))->exists($file->object_key));
    expect($files)->toHaveCount(19 * 6)->and($left)->toHaveCount(0);
});

it('refuses to run while sample mode is off', function (): void {
    SiteFixtures::setting('system.sample_mode', false);

    expect(fn () => videoSampleSeed())->toThrow(SampleModeRefusal::class)
        ->and(fn () => videoSampleReset())->toThrow(SampleModeRefusal::class)
        ->and(DB::table('health_videos')->count())->toBe(0);
});
