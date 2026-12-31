<?php

declare(strict_types=1);

use App\Core\Http\PublicUrl;
use App\Modules\Education\Models\HealthVideo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/* The switch of the staff for the public website (plan-WP-23 decision 24). */

beforeEach(function (): void {
    VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

function switchPress(HealthVideo $video, bool $isPublic = true): int
{
    return VideoFixtures::send('PUT', "/admin/videos/{$video->id}/public", ['is_public' => $isPublic])->getStatusCode();
}

it('puts a video on the public website and takes it off again, with a line in the history each time and no old page', function (): void {
    $video = VideoFixtures::approved($this->doctor, over: ['has_speech' => false, 'public_allowed' => true]);
    $version = VideoFixtures::version($video);
    VideoFixtures::onAdmin('CE');

    expect(switchPress($video))->toBe(303)->and(switchPress($video))->toBe(303)
        ->and($video->refresh()->is_public)->toBeTrue()
        ->and(VideoFixtures::version($video))->toBe($version);
    expect(switchPress($video, false))->toBe(303)->and($video->refresh()->is_public)->toBeFalse()
        ->and(VideoVisits::audits($video->id))->toBe(['video.website_on', 'video.website_off']);
});

it('says what is missing: subtitles when somebody speaks, and the yes of the doctor', function (): void {
    $silent = VideoFixtures::approved($this->doctor, over: ['has_speech' => false, 'public_allowed' => false]);
    $mute = VideoFixtures::company('published', ['has_speech' => true, 'caption_file_id' => null]);
    VideoFixtures::onAdmin('CE');
    $code = fn (HealthVideo $video): ?string => VideoFixtures::send('PUT', "/admin/videos/{$video->id}/public", ['is_public' => true])->assertStatus(422)->json('code');

    expect($code($silent))->toBe('website_not_allowed')->and($code($mute))->toBe('captions_missing')
        ->and(HealthVideo::query()->where('is_public', true)->count())->toBe(0);
});

it('puts nothing there that is not published', function (): void {
    $video = VideoFixtures::video($this->doctor, 'in_review', ['public_allowed' => true]);
    VideoFixtures::onAdmin('CE');
    expect(VideoFixtures::send('PUT', "/admin/videos/{$video->id}/public", ['is_public' => true])->assertStatus(409)->json('code'))->toBe('video_state_changed');
});

it('is for who may change the website, and the page of the video has the button only for them', function (string $role, bool $may): void {
    $video = VideoFixtures::approved($this->doctor, over: ['has_speech' => false, 'public_allowed' => true]);
    VideoFixtures::onAdmin($role);
    expect(switchPress($video))->toBe($may ? 303 : 403)->and($video->refresh()->is_public)->toBe($may)
        ->and(VideoVisits::open("/admin/videos/{$video->id}", 'admin/videos/show')['actions']['website'])->toBe($may ? PublicUrl::to("/admin/videos/{$video->id}/public") : null);
})->with([['CE', true], ['ML', false]]);

it('tells the page why the button would refuse', function (): void {
    $silent = VideoFixtures::approved($this->doctor, over: ['has_speech' => false, 'public_allowed' => false]);
    VideoFixtures::onAdmin('CE');
    expect(VideoVisits::open("/admin/videos/{$silent->id}", 'admin/videos/show')['websiteLacks'])->toBe(['doctors_yes']);
    DB::table('health_videos')->where('id', $silent->id)->update(['public_allowed' => true]);
    expect(VideoVisits::open("/admin/videos/{$silent->id}", 'admin/videos/show')['websiteLacks'])->toBe([]);
});
