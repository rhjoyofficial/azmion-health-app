<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Http\PublicUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/* The subtitles away again, and the cover back to the picture out of the film (left over from the walk of WP-23a). */

beforeEach(function (): void {
    VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

it('takes the subtitles of a doctor away, once, with the version of the page', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready', ['caption_file_id' => VideoFixtures::file('text/vtt')]);
    $old = $video->caption_file_id;
    VideoFixtures::onConsole($this->doctor);
    $page = fn (): array => VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit');
    expect($page()['actions']['removeCaptions'])->toBe(PublicUrl::to("/console/videos/{$video->id}/captions"));

    VideoFixtures::send('DELETE', "/console/videos/{$video->id}/captions", ['version' => 'W/"old"'])->assertStatus(409);
    VideoFixtures::send('DELETE', "/console/videos/{$video->id}/captions", ['version' => VideoFixtures::version($video)])->assertStatus(303);

    expect($video->refresh()->caption_file_id)->toBeNull()
        ->and(StoredFile::query()->findOrFail($old)->deleted_at)->not->toBeNull()
        ->and($page()['actions']['removeCaptions'])->toBeNull()
        ->and(VideoVisits::audits($video->id))->toBe(['video.captions_removed']);
});

it('takes a company video off the public website with its subtitles when somebody speaks, and leaves a silent one there', function (bool $speaks): void {
    $video = VideoFixtures::company('published', ['has_speech' => $speaks, 'caption_file_id' => VideoFixtures::file('text/vtt')]);
    DB::table('health_videos')->where('id', $video->id)->update(['is_public' => true]);
    VideoFixtures::onAdmin('CE');
    VideoFixtures::send('DELETE', "/admin/videos/{$video->id}/captions", ['version' => VideoFixtures::version($video)])->assertStatus(303);

    expect($video->refresh()->is_public)->toBe(! $speaks)
        ->and(VideoVisits::audits($video->id))->toBe($speaks ? ['video.captions_removed', 'video.website_off'] : ['video.captions_removed']);
})->with([true, false]);

it('puts the picture out of the film back, and the own cover goes', function (): void {
    $film = VideoFixtures::file('image/webp');
    $own = VideoFixtures::file('image/webp');
    $video = VideoFixtures::video($this->doctor, 'ready', ['cover_file_id' => $own, 'film_cover_file_id' => $film]);
    VideoFixtures::onConsole($this->doctor);
    $actions = fn (): array => VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit')['actions'];
    expect($actions()['filmCover'])->toBe(PublicUrl::to("/console/videos/{$video->id}/cover"));
    VideoFixtures::send('DELETE', "/console/videos/{$video->id}/cover", ['version' => VideoFixtures::version($video)])->assertStatus(303);

    expect($video->refresh()->cover_file_id)->toBe($film)
        ->and(StoredFile::query()->findOrFail($own)->deleted_at)->not->toBeNull()
        ->and(StoredFile::query()->findOrFail($film)->deleted_at)->toBeNull()
        ->and($actions()['filmCover'])->toBeNull()
        ->and(VideoVisits::audits($video->id))->toBe(['video.cover_reset']);

    // Pressed twice, or a film of before 31 December: there is no other picture.
    VideoFixtures::send('DELETE', "/console/videos/{$video->id}/cover", ['version' => VideoFixtures::version($video)])->assertStatus(303);
    expect($video->refresh()->cover_file_id)->toBe($film);
});

it('changes nothing of a video that waits for its answer', function (): void {
    $video = VideoFixtures::video($this->doctor, 'in_review', ['caption_file_id' => VideoFixtures::file('text/vtt')]);
    VideoFixtures::onConsole($this->doctor);
    foreach (['captions', 'cover'] as $part) {
        expect(VideoFixtures::send('DELETE', "/console/videos/{$video->id}/{$part}", ['version' => VideoFixtures::version($video)])->assertStatus(409)->json('code'))->toBe('video_in_review');
    }
});
