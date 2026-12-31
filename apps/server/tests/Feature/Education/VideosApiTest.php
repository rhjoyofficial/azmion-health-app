<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesVideos;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * The health videos of the patient app (plan-WP-23 "Routes", spec/05 M16): the rules are those of the website of a signed-in person and
 * their tests; here is that the doors ask for a token, that the answers have the shape of openapi.yaml, and that a film is played with it.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor(['title' => 'Dr.']);
    $this->user = FlowsFixtures::patient();
    $this->token = PeopleFixtures::app($this->user);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** One question of the app. $path as openapi.yaml writes it when the answer is held to the file. */
function videosApi(string $method, string $url, int $status, string $path = '', array $body = [], array $headers = []): TestResponse
{
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $answer = test()->json($method, str_starts_with($url, '/api/') ? $url : "/api/v1{$url}", $body, [...test()->token, 'Idempotency-Key' => (string) Str::uuid(), ...$headers]);
    expect($answer->getStatusCode())->toBe($status, "{$method} {$url}: ".substr((string) $answer->baseResponse->getContent(), 0, 300));
    if ($path !== '') {
        OpenApiAnswer::assertMatches($path, strtolower($method), $answer);
    }

    return $answer;
}

/** A video whose pieces, subtitles and cover are real files. */
function videosApiReal(): HealthVideo
{
    $video = VideoFixtures::approved(test()->doctor, over: ['title' => 'Sample: sleep']);
    app(FileStore::class)->storeGenerated(ObjectPath::healthVideoCoverVariant(SiteFixturesVideos::cover($video, []), 480), 'a picture', 'image/webp');
    VideoVisits::realVersions($video);
    $file = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoCaptions($video->id), "WEBVTT\n\n00:00.000 --> 00:02.000\nSample\n", 'text/vtt');
    VideoVisits::unguarded('health_videos', fn () => DB::table('health_videos')->where('id', $video->id)->update(['caption_file_id' => $file->id]));

    return $video->refresh();
}

it('lists the topics and the videos, a page at a time, in the shape of the file', function (): void {
    $video = videosApiReal();
    VideoFixtures::approved($this->doctor, at: '2027-01-09 05:00:00+00');
    VideoFixtures::video($this->doctor, 'in_review');
    SiteFixtures::setting('site.videos_per_page', 1);

    $topics = videosApi('GET', '/videos/topics', 200, '/videos/topics')->json('data');
    expect($topics)->not->toBeEmpty()->and(array_keys($topics[0]))->toBe(['key', 'name']);

    $first = videosApi('GET', '/videos?language=bn', 200, '/videos');
    expect($first->json('data'))->toHaveCount(1)
        ->and($first->json('data.0.id'))->toBe($video->id)
        ->and($first->json('data.0.publisher'))->toBe(['name' => 'Dr. '.$this->doctor->full_name, 'bmdc_number' => $this->doctor->bmdc_number])
        ->and($first->json('data.0.cover.url'))->toStartWith("/api/v1/media/video-covers/{$video->id}/")
        ->and($first->json('meta.has_more'))->toBeTrue();
    $second = videosApi('GET', (string) $first->json('links.next'), 200, '/videos');
    expect($second->json('data'))->toHaveCount(1)->and($second->json('data.0.id'))->not->toBe($video->id)
        ->and($second->json('meta'))->toBe(['limit' => 1, 'has_more' => false, 'next_cursor' => null])
        ->and($second->json('links.next'))->toBeNull();

    foreach (['language=de', 'topic=no_such_topic', 'q=a', 'cursor=x', 'q[]=ab'] as $bad) {
        videosApi('GET', "/videos?{$bad}", 422, '/videos');
    }
});

it('shows one video, plays both versions with the token, and counts one view a day of the app without a name', function (): void {
    $video = videosApiReal();
    $one = videosApi('GET', "/videos/{$video->id}", 200, '/videos/{id}')->json('data');
    expect($one)->toMatchArray(['id' => $video->id, 'doctor_id' => $this->doctor->id, 'language' => $video->language])
        ->and($one['health_note'])->not->toBe('')
        ->and($one['bytes'])->toHaveKeys(['standard', 'low_data']);

    foreach (['', '?quality=low_data', '?quality=standard'] as $query) {
        $play = videosApi('GET', "/videos/{$video->id}/stream{$query}", 200, '/videos/{id}/stream');
        expect($play->headers->get('Cache-Control'))->toContain('no-store')
            ->and($play->json('data.quality'))->toBe($query === '?quality=low_data' ? 'low_data' : 'standard');
    }
    foreach ([$play->json('data.standard'), $play->json('data.low_data')] as $address) {
        expect($address)->toStartWith('/api/v1/media/videos/');
        videosApi('GET', $address, 206, headers: ['Range' => 'bytes=0-9']);
        videosApi('GET', strtok($address, '?'), 403);
    }
    videosApi('GET', $one['captions_url'], 200);
    videosApi('GET', $one['cover']['url'], 200);

    videosApi('POST', "/videos/{$video->id}/events", 204, '/videos/{id}/events', ['event' => 'complete', 'quality' => 'low_data']);
    videosApi('POST', "/videos/{$video->id}/events", 204, '/videos/{id}/events', ['event' => 'complete']);
    videosApi('POST', "/videos/{$video->id}/events", 422, '/videos/{id}/events', ['event' => 'play']);
    $events = DB::table('health_video_events')->where('video_id', $video->id)->get();
    expect($events->countBy('event')->all())->toEqual(['play' => 1, 'complete' => 1])
        ->and($events->pluck('surface')->unique()->all())->toBe(['patient_app'])
        ->and($events->pluck('user_id')->filter()->all())->toBe([]);
});

it('stops at the next piece when the doctor is suspended while the film plays', function (): void {
    $video = videosApiReal();
    $address = videosApi('GET', "/videos/{$video->id}/stream", 200)->json('data.standard');
    videosApi('GET', $address, 206, headers: ['Range' => 'bytes=0-9']);
    $this->doctor->forceFill(['status' => 'suspended', 'is_bookable' => false])->saveQuietly();

    videosApi('GET', $address, 404, headers: ['Range' => 'bytes=0-9']);
    videosApi('GET', "/videos/{$video->id}", 404, '/videos/{id}');
    videosApi('GET', "/videos/{$video->id}/stream", 404, '/videos/{id}/stream');
    expect(videosApi('GET', '/videos', 200, '/videos')->json('data'))->toBe([]);
});

it('takes one open report of a person', function (): void {
    $video = VideoFixtures::approved($this->doctor);
    videosApi('POST', "/videos/{$video->id}/reports", 422, '/videos/{id}/reports', ['reason' => 'boring']);
    videosApi('POST', "/videos/{$video->id}/reports", 204, '/videos/{id}/reports', ['reason' => 'person_shown', 'note' => ' My neighbour ']);
    expect(HealthVideoReport::query()->sole()->only(['reporter_user_id', 'note']))->toBe(['reporter_user_id' => $this->user->id, 'note' => 'My neighbour']);
    expect(videosApi('POST', "/videos/{$video->id}/reports", 409, '/videos/{id}/reports', ['reason' => 'other'])->json('code'))->toBe('already_reported');
});

it('opens no door without the token of a patient', function (?Closure $token): void {
    $video = VideoFixtures::approved($this->doctor);
    $status = 401;
    $this->token = ['Accept-Language' => 'en'];
    if ($token !== null) {
        $status = 403;
        $this->token = ['Authorization' => 'Bearer '.$token(test()->doctor->user)];
    }
    foreach (['GET /videos', 'GET /videos/topics', "GET /videos/{$video->id}", "GET /videos/{$video->id}/stream", "POST /videos/{$video->id}/events", "POST /videos/{$video->id}/reports", "GET /media/video-captions/{$video->id}", "GET /media/video-covers/{$video->id}/480"] as $door) {
        [$method, $url] = explode(' ', $door);
        videosApi($method, $url, $status);
    }
})->with([
    'nobody' => [null],
    'the app of the doctor' => [fn (User $user): string => FlowsFixtures::bareToken($user, ['app:doctor'])],
]);

it('is off as a whole when the switch of the videos is off', function (): void {
    $video = VideoFixtures::approved($this->doctor);
    SiteFixtures::setting('videos.enabled', false);
    foreach (['/videos', '/videos/topics', "/videos/{$video->id}", "/videos/{$video->id}/stream"] as $url) {
        videosApi('GET', $url, 404);
    }
});
