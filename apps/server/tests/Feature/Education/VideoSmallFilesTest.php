<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Education\Actions\StoreVideoCover;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\ApplyFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * The cover and the subtitles of a video (plan-WP-23 decisions 10 and 24): written new by the server, the old ones gone after the
 * commit, nothing left over from a refusal, and the state stays. What a WebVTT file may hold is SubtitlesTest.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    $this->login = VideoFixtures::onConsole($this->doctor);
    $this->video = VideoFixtures::video($this->doctor, 'ready');
    $this->vtt = "WEBVTT\n\n00:01.000 --> 00:02.000\nHello";
    $this->live = fn (): int => StoredFile::query()->whereNull('deleted_at')->count();
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

it('changes the cover, draws it anew and removes the old one with its copies', function (): void {
    $url = "/console/videos/{$this->video->id}/cover";
    VideoVisits::file($url, 'cover', ApplyFixtures::pictureWithExif('MARKER-EXIF'), VideoFixtures::version($this->video), 'MARKER-name.jpg')->assertStatus(303);
    $first = (string) $this->video->refresh()->cover_file_id;
    $old = StoreVideoCover::fileIds($first);
    expect(count($old))->toBeGreaterThan(1);

    VideoVisits::file($url, 'cover', ApplyFixtures::picture(1280, 720, 'png', 2), VideoFixtures::version($this->video))->assertStatus(303);
    $this->video->refresh();
    expect($this->video->cover_file_id)->not->toBe($first)->and($this->video->status)->toBe('ready')
        ->and(StoredFile::query()->whereIn('id', $old)->whereNull('deleted_at')->count())->toBe(0)
        ->and(VideoVisits::audits($this->video->id))->toBe(['video.cover_changed', 'video.cover_changed'])
        ->and((string) json_encode([DB::table('files')->get()->map(fn ($row) => $row->original_name_enc), DB::table('audit_logs')->pluck('after')]))->not->toContain('MARKER');
});

it('gives a new cover and new subtitles a new address, so an open page does not go on showing the old ones', function (): void {
    $page = fn (): array => VideoVisits::open("/console/videos/{$this->video->id}", 'console/videos/edit')['preview'];
    $change = function (string $what, string $bytes): void {
        VideoVisits::file("/console/videos/{$this->video->id}/{$what}", $what, $bytes, VideoFixtures::version($this->video->refresh()))->assertStatus(303);
    };
    $change('cover', ApplyFixtures::picture());
    $change('captions', $this->vtt);
    $first = $page();
    expect($page())->toBe($first);
    $change('cover', ApplyFixtures::picture(1280, 720, 'png', 2));
    expect($page()['coverUrl'])->not->toBe($first['coverUrl'])->and($page()['captionsUrl'])->toBe($first['captionsUrl']);
    $change('captions', str_replace('Hello', 'Again', $this->vtt));
    $last = $page();

    $this->video->refresh();
    expect($last['captionsUrl'])->not->toBe($first['captionsUrl'])
        ->and((string) test()->get($last['captionsUrl'])->assertOk()->streamedContent())->toContain('Again')
        ->and((string) json_encode($last))->not->toContain(substr($this->video->cover_file_id, 0, 8))->not->toContain(substr($this->video->caption_file_id, -8));
    test()->get($last['coverUrl'])->assertOk();
});

it('refuses what is no picture, too large, or from an old page, and keeps no file of it', function (): void {
    $url = "/console/videos/{$this->video->id}/cover";
    $version = VideoFixtures::version($this->video);
    $before = ($this->live)();

    VideoVisits::file($url, 'cover', "%PDF-1.7\nno picture", $version)->assertStatus(422)->assertJsonPath('code', 'picture_unreadable');
    test()->post($url, ['version' => $version], ['Accept' => 'application/json'])->assertStatus(422);
    test()->post($url, ['cover' => 'a word', 'version' => $version], ['Accept' => 'application/json'])->assertStatus(422);
    VideoVisits::file($url, 'cover', ApplyFixtures::picture(), 'old')->assertStatus(409)->assertJsonPath('code', 'stale_write');
    expect(($this->live)())->toBe($before)->and($this->video->refresh()->cover_file_id)->toBeNull();
});

it('changes the subtitles in every state before sending, and leaves a sent back video where it is', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    $url = "/console/videos/{$video->id}/captions";
    VideoVisits::file($url, 'captions', $this->vtt, VideoFixtures::version($video), 'MARKER.vtt')->assertStatus(303);
    $first = (string) $video->refresh()->caption_file_id;
    VideoVisits::file($url, 'captions', str_replace('Hello', 'Again', $this->vtt), VideoFixtures::version($video))->assertStatus(303);

    $video->refresh();
    expect($video->status)->toBe($state)
        ->and(StoredFile::query()->findOrFail($first)->isDeleted())->toBeTrue()
        ->and(StoredFile::query()->findOrFail($video->caption_file_id)->mime)->toBe('text/vtt')
        ->and(VideoVisits::audits($video->id))->toBe(['video.captions_changed', 'video.captions_changed'])
        ->and((string) test()->get("/console/media/video-captions/{$video->id}")->assertOk()->streamedContent())->toContain('Again')->not->toContain('Hello');
})->with(['ready', 'rejected', 'unpublished']);

it('refuses subtitles that are too large, unreadable or from an old page, and keeps no file of them', function (): void {
    $url = "/console/videos/{$this->video->id}/captions";
    $version = VideoFixtures::version($this->video);
    $before = ($this->live)();

    VideoVisits::file($url, 'captions', $this->vtt.str_repeat("\nmore words", 60_000), $version)->assertStatus(413)->assertJsonPath('code', 'captions_too_large');
    VideoVisits::file($url, 'captions', "1\n00:00:01,000 --> 00:00:02,000\nSubRip", $version)->assertStatus(422)->assertJsonPath('code', 'captions_unreadable');
    test()->post($url, ['version' => $version], ['Accept' => 'application/json'])->assertStatus(422);
    VideoVisits::file($url, 'captions', $this->vtt, 'old')->assertStatus(409)->assertJsonPath('code', 'stale_write');
    expect(($this->live)())->toBe($before)->and($this->video->refresh()->caption_file_id)->toBeNull();
});

it('lets staff give a live company video a cover and subtitles, and none to a doctor video', function (): void {
    VideoFixtures::onAdmin('CE');
    $company = VideoFixtures::company('published');
    VideoVisits::file("/admin/videos/{$company->id}/cover", 'cover', ApplyFixtures::picture(), VideoFixtures::version($company))->assertStatus(303);
    VideoVisits::file("/admin/videos/{$company->id}/captions", 'captions', $this->vtt, VideoFixtures::version($company))->assertStatus(303);
    expect($company->refresh()->cover_file_id)->not->toBeNull()->and($company->caption_file_id)->not->toBeNull()->and($company->status)->toBe('published');

    VideoFixtures::onAdmin('ADM');
    $published = VideoFixtures::video($this->doctor, 'published');
    VideoVisits::file("/admin/videos/{$published->id}/cover", 'cover', ApplyFixtures::picture(), VideoFixtures::version($published))->assertNotFound();
    VideoVisits::file("/admin/videos/{$published->id}/captions", 'captions', $this->vtt, VideoFixtures::version($published))->assertNotFound();
});

it('puts nothing on a film that is gone or that was thrown away while the file came', function (): void {
    $other = VideoFixtures::video(VideoFixtures::doctor(), 'ready');
    $before = ($this->live)();
    VideoVisits::file("/console/videos/{$other->id}/cover", 'cover', ApplyFixtures::picture(), VideoFixtures::version($other))->assertNotFound();
    VideoVisits::file("/console/videos/{$other->id}/captions", 'captions', $this->vtt, VideoFixtures::version($other))->assertNotFound();
    expect(($this->live)())->toBe($before);
});

it('changes nothing while the storage does not answer, and the video keeps the file it has', function (string $what): void {
    $column = $what === 'cover' ? 'cover_file_id' : 'caption_file_id';
    $video = VideoFixtures::video($this->doctor, 'ready', [$column => VideoFixtures::file($what === 'cover' ? 'image/jpeg' : 'text/vtt')]);
    $before = [($this->live)(), $video->getAttribute($column), VideoFixtures::version($video)];
    $disk = config('filesystems.disks.s3');
    config(['filesystems.disks.s3' => ['endpoint' => 'http://127.0.0.1:9'] + $disk]);
    app()->forgetInstance(FileStore::class);

    $answer = VideoVisits::file("/console/videos/{$video->id}/{$what}", $what, $what === 'cover' ? ApplyFixtures::picture() : $this->vtt, VideoFixtures::version($video));

    expect($answer->getStatusCode())->toBeGreaterThanOrEqual(500)
        ->and([($this->live)(), $video->refresh()->getAttribute($column), VideoFixtures::version($video)])->toBe($before);
    config(['filesystems.disks.s3' => $disk]);
    app()->forgetInstance(FileStore::class);
})->with(['cover', 'captions']);
