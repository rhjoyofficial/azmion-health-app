<?php

declare(strict_types=1);

use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\ShownPerson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplyFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * What somebody approves or patients watch does not move (plan-WP-23 decision 13): a doctor's video in review or published refuses
 * every change, each route by itself. Taken off, changed and sent again it works. A film that is gone refuses them all (31).
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    VideoFixtures::onConsole($this->doctor);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** Every route of C that changes what is in a video. @return array<string, int|string|null> route => the code of its answer */
function videoLiveAnswers(HealthVideo $video): array
{
    $url = "/console/videos/{$video->id}";
    $version = VideoFixtures::version($video);
    $code = fn ($answer): int|string|null => $answer->getStatusCode() === 409 ? $answer->json('code') : $answer->getStatusCode();

    return [
        'text' => $code(VideoFixtures::send('PATCH', $url, [...$video->only(['description', 'topic_id', 'language', 'has_speech']), 'title' => 'Sample: another title', 'version' => $version])),
        'cover' => $code(VideoVisits::file("{$url}/cover", 'cover', ApplyFixtures::picture(), $version)),
        'captions' => $code(VideoVisits::file("{$url}/captions", 'captions', "WEBVTT\n\n00:01.000 --> 00:02.000\nHello", $version)),
        'film' => $code(VideoFixtures::send('POST', "{$url}/another-film", ['version' => $version])),
    ];
}

it('refuses every change with one code, and leaves the row as it was', function (string $state, string $code): void {
    $video = VideoFixtures::video($this->doctor, $state);
    $files = DB::table('files')->whereNull('deleted_at')->count();

    expect(videoLiveAnswers($video))->toBe(['text' => $code, 'cover' => $code, 'captions' => $code, 'film' => $code])
        ->and(DB::table('files')->whereNull('deleted_at')->count())->toBe($files);
    $page = VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit');
    expect(array_filter(array_intersect_key($page['actions'], array_flip(['save', 'upload', 'anotherFilm', 'cover', 'captions', 'remove']))))->toBe([]);
})->with([['in_review', 'video_in_review'], ['published', 'video_is_live']]);

it('refuses every change of a video whose film is gone', function (): void {
    Queue::fake();
    $video = VideoFixtures::video($this->doctor, 'rejected');
    DB::transaction(fn () => app(ShownPerson::class)->mark($video));

    expect(videoLiveAnswers($video->refresh()))->toBe(['text' => 'film_gone', 'cover' => 'film_gone', 'captions' => 'film_gone', 'film' => 'film_gone']);
    $page = VideoVisits::open("/console/videos/{$video->id}", 'console/videos/edit');
    expect($page['film']['state'])->toBe('gone')->and($page['film']['goneBecause'])->toContain('a person is shown')->and($page['preview'])->toBeNull()
        ->and($page['personShown'])->not->toBeNull()
        ->and(array_keys(array_filter($page['actions'])))->toEqualCanonicalizing(['website', 'back']);
});

it('works after taking off: changed, sent again and approved it is live with the new words', function (): void {
    $video = VideoFixtures::video($this->doctor, 'published');
    $url = "/console/videos/{$video->id}";
    VideoFixtures::send('POST', "{$url}/withdraw", ['reason' => 'A better title'])->assertStatus(303);
    $this->clock->advance('1 minute');
    VideoFixtures::send('PATCH', $url, [...$video->only(['description', 'topic_id', 'language', 'has_speech']), 'title' => 'Sample: a better title', 'version' => VideoFixtures::version($video)])->assertStatus(303);
    VideoFixtures::send('POST', "{$url}/submit", VideoVisits::promises($video))->assertStatus(303);
    VideoFixtures::onAdmin('ML');
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/review", VideoVisits::approval($video))->assertStatus(303);
    VideoVisits::commitChecks();

    expect($video->refresh()->status)->toBe('published')->and($video->title)->toBe('Sample: a better title');
});
