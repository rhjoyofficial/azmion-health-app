<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\VideoKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\Support\ReviewFixtures;
use Tests\Support\SiteFixturesVideos as Rows;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoPagesContract;
use Tests\Support\VideoVisits;

/*
 * The health videos of a signed-in patient (plan-WP-23 decisions 19, 20, 22 and 29): what the two pages send, who gets a cover and
 * the subtitles, and that nothing a patient may not know stands on them.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor(['title' => 'Dr.']);
    $this->patient = VideoFixtures::onApp();
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** The subtitles of a video: a real file behind the row. */
function patientVideoCaptions(HealthVideo $video): string
{
    $file = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoCaptions($video->id), "WEBVTT\n\n00:00.000 --> 00:02.000\nSample\n", 'text/vtt');
    VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $video->id)->update(['caption_file_id' => $file->id]));

    return $file->id;
}

it('sends a list with what its cards show and nothing else', function (): void {
    $video = VideoFixtures::approved($this->doctor, over: ['title' => 'Sample: sleep', 'duration_seconds' => 185]);
    Rows::cover($video);
    $page = VideoVisits::open('/app/videos', 'patient/videos/index');

    expect($page['videos'])->toHaveCount(1)
        ->and($page['videos'][0])->toMatchArray([
            'title' => 'Sample: sleep', 'seconds' => 185, 'publishedOn' => '2027-01-10', 'href' => "/app/videos/{$video->id}",
            'publisher' => ['name' => 'Dr. '.$this->doctor->full_name, 'bmdcNumber' => $this->doctor->bmdc_number],
        ])
        ->and($page['videos'][0]['picture']['url'])->toBe("/app/media/video-covers/{$video->id}/960")
        ->and([$page['olderCursor'], $page['laterPage'], $page['empty']])->toBe([null, false, false])
        ->and($page['filters']['language'])->toBe('bn')
        ->and($page['healthNote'])->not->toBe('');
});

it('sends the page of a video with its note, its subtitles and the way to book the doctor', function (): void {
    $video = VideoFixtures::approved($this->doctor, over: ['description' => "One.\nTwo."]);
    patientVideoCaptions($video);
    $page = VideoVisits::open("/app/videos/{$video->id}", 'patient/videos/show');

    expect($page['captionsUrl'])->toBe("/app/media/video-captions/{$video->id}")
        ->and($page['description'])->toBe("One.\nTwo.")
        ->and($page['bookHref'])->toBe(route('app.book.doctor', ['doctor' => $this->doctor->id], false))
        ->and($page['bytes'])->toBe(['standard' => 4096, 'lowData' => 4096])
        ->and($page['play'])->toBe("/app/videos/{$video->id}/play")
        ->and($page['healthNote'])->not->toBe('');

    $company = VideoFixtures::company('published');
    expect(VideoVisits::open("/app/videos/{$company->id}", 'patient/videos/show')['bookHref'])->toBeNull();
});

it('opens a video of the other language too: an address that somebody sent works', function (): void {
    $video = VideoFixtures::approved($this->doctor, over: ['language' => 'en']);

    expect(VideoVisits::open("/app/videos/{$video->id}", 'patient/videos/show')['language'])->toBe('en')
        ->and(VideoVisits::open('/app/videos', 'patient/videos/index')['videos'])->toBe([])
        ->and(VideoVisits::open('/app/videos?language=en', 'patient/videos/index')['videos'])->toHaveCount(1);
});

it('shows no status, no number of views, no uploader, no reviewer and no id of a file', function (): void {
    $video = VideoFixtures::approved($this->doctor);
    DB::table('health_videos')->where('id', $video->id)->update(['play_count' => 4711]);
    $video->refresh();
    $sent = json_encode([VideoVisits::open('/app/videos', 'patient/videos/index'), VideoVisits::open("/app/videos/{$video->id}", 'patient/videos/show')], JSON_THROW_ON_ERROR);

    foreach (['4711', $video->uploaded_by, (string) $video->reviewed_by, (string) $video->source_file_id, Rows::fileIdOf($video), 'published"', 'row_version'] as $private) {
        expect($sent)->not->toContain($private);
    }
});

it('leads page after page, and sends a bad search, topic, language or cursor back to the list with what is good', function (): void {
    ReviewFixtures::setting('site.videos_per_page', 3);
    foreach (range(1, 4) as $day) {
        VideoFixtures::approved($this->doctor, at: "2027-01-0{$day} 05:00:00+00");
    }
    $first = VideoVisits::open('/app/videos', 'patient/videos/index');
    $second = VideoVisits::open("/app/videos?cursor={$first['olderCursor']}", 'patient/videos/index');

    expect($first['videos'])->toHaveCount(3)->and($second['videos'])->toHaveCount(1)
        ->and([$second['olderCursor'], $second['laterPage']])->toBe([null, true]);
    foreach (['cursor=nothing', 'cursor=0194b3a0-0000-7000-8000-0000000000aa', 'topic=no-such-topic', 'language=fr', 'q=x'] as $bad) {
        test()->get("/app/videos?{$bad}")->assertRedirect('/app/videos');
    }
    test()->get('/app/videos?q=ab&language=fr')->assertRedirect('/app/videos?q=ab');
});

it('serves the cover and the subtitles privately, only while the video is shown', function (): void {
    $video = VideoFixtures::approved($this->doctor);
    test()->get("/app/media/video-covers/{$video->id}/480")->assertNotFound();
    app(FileStore::class)->storeGenerated(ObjectPath::healthVideoCoverVariant(Rows::cover($video, []), 480), 'a picture', 'image/webp');
    patientVideoCaptions($video);
    expect(test()->get("/app/media/video-covers/{$video->id}/480")->assertOk()->streamedContent())->toBe('a picture');
    $answer = test()->get("/app/media/video-captions/{$video->id}")->assertOk();
    expect($answer->streamedContent())->toStartWith('WEBVTT')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    DB::table('doctors')->where('id', $this->doctor->id)->update(['is_bookable' => false]);
    test()->get("/app/media/video-captions/{$video->id}")->assertNotFound();
    test()->get("/app/media/video-covers/{$video->id}/480")->assertNotFound();
});

it('gives a guest the subtitles of a public video only', function (): void {
    $video = VideoFixtures::approved($this->doctor, isPublic: true);
    patientVideoCaptions($video);
    $private = VideoFixtures::approved($this->doctor);
    patientVideoCaptions($private);
    auth()->logout();

    expect(test()->get("/media/video-captions/{$video->id}")->assertOk()->streamedContent())->toStartWith('WEBVTT');
    test()->get("/media/video-captions/{$private->id}")->assertNotFound();
    DB::table('health_videos')->where('id', $video->id)->update(['is_public' => false]);
    test()->get("/media/video-captions/{$video->id}")->assertNotFound();
    test()->get("/app/media/video-captions/{$video->id}")->assertRedirect();
});

it('is a 404 everywhere while the videos are switched off', function (): void {
    $video = VideoFixtures::approved($this->doctor);
    ReviewFixtures::setting('videos.enabled', false);

    test()->get('/app/videos')->assertNotFound();
    test()->get("/app/videos/{$video->id}")->assertNotFound();
    VideoFixtures::send('POST', "/app/videos/{$video->id}/play")->assertNotFound();
    VideoFixtures::send('POST', "/app/videos/{$video->id}/complete", ['quality' => 'low_data'])->assertNotFound();
});

it('holds the press on "play" to its contract, and keeps it with nobody', function (): void {
    $video = VideoFixtures::approved($this->doctor);
    $answer = VideoFixtures::send('POST', "/app/videos/{$video->id}/play")->assertOk();

    expect(VideoPagesContract::typeMismatches('PatientVideoPlay', $answer->json()))->toBe([])
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and(Route::getRoutes()->getByName('app.videos.index')->gatherMiddleware())->toContain('can:'.VideoKeys::WATCH);
});
