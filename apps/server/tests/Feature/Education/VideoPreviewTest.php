<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\ShownPerson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoPagesContract;
use Tests\Support\VideoVisits;

/*
 * Who gets a byte of a film before the publication (plan-WP-23 decisions 29, 31 and 32): the policy at the press and at every
 * piece, never the original, the cover and the subtitles the same way. Real Garage S3, test buckets only.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    $this->video = VideoFixtures::video($this->doctor, 'in_review');
    $this->files = VideoVisits::realVersions($this->video);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** @return array{standard: string, lowData: string} the addresses a press on "play" gives */
function previewPlay(HealthVideo $video, string $side): array
{
    $answer = VideoFixtures::send('POST', "/{$side}/videos/{$video->id}/play")->assertOk();
    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store')->and(VideoPagesContract::typeMismatches('VideoPlay', $answer->json()))->toBe([]);

    return $answer->json();
}

function previewPiece(string $address): TestResponse
{
    return test()->get($address, ['Range' => 'bytes=0-1']);
}

it('plays both versions for the doctor and for who decides, each from its own address', function (): void {
    VideoFixtures::onConsole($this->doctor);
    $own = previewPlay($this->video, 'console');
    expect($own['standard'])->toStartWith("/console/media/videos/{$this->files['standard']}?")->and($own['lowData'])->toStartWith("/console/media/videos/{$this->files['low_data']}?");
    expect(previewPiece($own['standard'])->assertStatus(206)->streamedContent())->toBe('ss')
        ->and(previewPiece($own['lowData'])->assertStatus(206)->streamedContent())->toBe('ll');

    VideoFixtures::onAdmin('ML');
    $staff = previewPlay($this->video, 'admin');
    expect($staff['standard'])->toStartWith('/admin/media/videos/')->and(previewPiece($staff['standard'])->assertStatus(206)->streamedContent())->toBe('ss');
});

it('serves the original to nobody, also with a good signature', function (): void {
    $source = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoSource($this->video->id), 'the original', 'video/mp4');
    VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $this->video->id)->update(['source_file_id' => $source->id]));
    $address = fn (string $side): string => URL::temporarySignedRoute("{$side}.media.videos.play", $this->clock->now()->addHour(), ['file' => $source->id], absolute: false);

    VideoFixtures::onConsole($this->doctor);
    previewPiece($address('console'))->assertNotFound();
    VideoFixtures::onAdmin('ML');
    previewPiece($address('admin'))->assertNotFound();
});

it('asks again at every piece: an earlier address ends with the right', function (string $what): void {
    VideoFixtures::onAdmin('ML');
    $staff = previewPlay($this->video, 'admin')['standard'];
    VideoFixtures::onConsole($this->doctor);
    $own = previewPlay($this->video, 'console')['standard'];

    if ($what === 'taken back') {
        VideoFixtures::send('POST', "/console/videos/{$this->video->id}/take-back")->assertStatus(303);
        previewPiece($own)->assertStatus(206);
    } else {
        Queue::fake();
        VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $this->video->id)->update(['status' => 'rejected', 'review_note' => 'x', 'reviewed_at' => $this->clock->now(), 'reviewed_by' => AccessFixtures::staff(['ML'])->id]));
        DB::transaction(fn () => app(ShownPerson::class)->mark($this->video->refresh()));
        previewPiece($own)->assertNotFound();
        VideoFixtures::send('POST', "/console/videos/{$this->video->id}/play")->assertNotFound();
    }
    VideoFixtures::onAdmin('ML');
    previewPiece($staff)->assertNotFound();
    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/play")->assertNotFound();
})->with(['taken back', 'a person is shown']);

it('gives nothing to another doctor, to a content editor and to an address of the other side', function (): void {
    VideoFixtures::onConsole($this->doctor);
    $own = previewPlay($this->video, 'console')['standard'];
    VideoFixtures::onConsole(VideoFixtures::doctor());
    previewPiece($own)->assertNotFound();
    VideoFixtures::send('POST', "/console/videos/{$this->video->id}/play")->assertNotFound();

    VideoFixtures::onAdmin('ML');
    $staff = previewPlay($this->video, 'admin')['standard'];
    VideoFixtures::onAdmin('CE');
    previewPiece($staff)->assertNotFound();
    previewPiece(str_replace('/console/', '/admin/', $own))->assertForbidden();
});

it('has nothing to play while there is no film', function (): void {
    $empty = VideoFixtures::withoutFilm($this->doctor);
    VideoFixtures::onConsole($this->doctor);
    VideoFixtures::send('POST', "/console/videos/{$empty->id}/play")->assertNotFound();
});

it('gives cover and subtitles only from the signed-in address, asked every time and kept by nobody', function (): void {
    VideoFixtures::onConsole($this->doctor);
    $video = VideoFixtures::video($this->doctor, 'ready');
    VideoVisits::file("/console/videos/{$video->id}/cover", 'cover', ApplyFixtures::picture(), VideoFixtures::version($video))->assertStatus(303);
    VideoVisits::file("/console/videos/{$video->id}/captions", 'captions', "WEBVTT\n\n00:01.000 --> 00:02.000\nHello", VideoFixtures::version($video))->assertStatus(303);
    $preview = VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit')['preview'];
    expect($preview['coverUrl'])->toStartWith("/console/media/video-covers/{$video->id}/")->and($preview['captionsUrl'])->toBe("/console/media/video-captions/{$video->id}");

    foreach (['coverUrl' => 'image/webp', 'captionsUrl' => 'text/vtt'] as $prop => $type) {
        $answer = test()->get($preview[$prop])->assertOk();
        expect((string) $answer->headers->get('Content-Type'))->toStartWith($type)
            ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
            ->and((string) $answer->headers->get('X-Content-Type-Options'))->toBe('nosniff');
        test()->get(str_replace('/console/media', '/media', $preview[$prop]))->assertNotFound();
    }

    // Not sent: no member of staff has an address that answers.
    VideoFixtures::onAdmin('ML');
    test()->get(str_replace('/console/', '/admin/', $preview['coverUrl']))->assertNotFound();
    test()->get("/admin/media/video-captions/{$video->id}")->assertNotFound();
    // Another doctor neither.
    VideoFixtures::onConsole(VideoFixtures::doctor());
    test()->get($preview['coverUrl'])->assertNotFound();
    test()->get($preview['captionsUrl'])->assertNotFound();
});
