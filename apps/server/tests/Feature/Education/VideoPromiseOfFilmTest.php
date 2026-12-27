<?php

declare(strict_types=1);

use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Models\HealthVideoStatement;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\VideoPromises;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\FilmFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * A promise belongs to one film (plan-WP-23 decision 16): the three ticks for one film say nothing about the next one, and words
 * that were changed since are promised again. The page empties its ticks; here the server is asked as a page would that does not.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
});

afterEach(function (): void {
    FilmFixtures::removeObjects();
    File::deleteDirectory(config()->string('core.films.folder'));
});

/** @param array<string, mixed> $over */
function promiseOpen(HealthVideo $video, int $size, array $over = []): TestResponse
{
    return VideoFixtures::send('POST', "/admin/videos/{$video->id}/upload", ['size_bytes' => $size, 'extension' => 'mp4', ...$over]);
}

/** @return array{promises: array<string, bool>, wording_version: string} */
function promiseGiven(string $version = VideoPromises::VERSION): array
{
    return ['promises' => array_fill_keys(VideoPromises::KEYS, true), 'wording_version' => $version];
}

function promiseAnotherFilm(HealthVideo $video, string $surface): void
{
    VideoFixtures::send('POST', "/{$surface}/videos/{$video->id}/another-film", ['version' => VideoFixtures::version($video)])->assertStatus(303);
}

// ---------------------------------------------------------------- A company film: promised before the first piece

it('asks for a new promise when staff choose another film, also of the same size', function (): void {
    $staff = VideoFixtures::onAdmin('CE');
    $video = VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null, 'uploaded_by' => $staff->id]);
    promiseOpen($video, 5000, promiseGiven())->assertCreated();
    $first = HealthVideoUpload::query()->sole();

    promiseAnotherFilm($video, 'admin');
    expect($first->refresh()->status)->toBe('ended');

    promiseOpen($video, 5000)->assertStatus(422)->assertJsonPath('code', 'promises_missing');
    expect(HealthVideoUpload::query()->where('status', 'open')->exists())->toBeFalse();

    $this->clock->advance('1 minute');
    promiseOpen($video, 5000, promiseGiven())->assertCreated();
    $second = HealthVideoUpload::query()->where('status', 'open')->sole();
    expect($second->promised_at)->toEqual($this->clock->now())->and($second->promised_at)->not->toEqual($first->promised_at);
});

it('asks for a new promise for a company video that had a film, though the old film has its proof', function (string $state): void {
    $staff = VideoFixtures::onAdmin('CE');
    $video = VideoFixtures::company($state, ['uploaded_by' => $staff->id]);
    $proofs = HealthVideoStatement::query()->where('video_id', $video->id)->count();

    promiseAnotherFilm($video, 'admin');
    expect($video->refresh()->source_file_id)->toBeNull();
    promiseOpen($video, 5000)->assertStatus(422)->assertJsonPath('code', 'promises_missing');
    // The promise of the old film stays as it was: it is the proof for that one.
    expect(HealthVideoStatement::query()->where('video_id', $video->id)->count())->toBe($proofs);
})->with(['unpublished', 'failed']);

it('takes no promise in older words for a company film, new or under way', function (): void {
    $staff = VideoFixtures::onAdmin('CE');
    $video = VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null, 'uploaded_by' => $staff->id]);
    promiseOpen($video, 5000, promiseGiven('2026-12-2'))->assertStatus(409)->assertJsonPath('code', 'wording_changed');

    $open = VideoFixtures::upload($video, 5000, over: ['user_id' => $staff->id, 'wording_version' => '2026-12-2', 'promised_at' => now()]);
    promiseOpen($video, 5000, promiseGiven('2026-12-2'))->assertStatus(409)->assertJsonPath('code', 'wording_changed');
    promiseOpen($video, 5000)->assertStatus(422)->assertJsonPath('code', 'promises_missing');
    expect($open->refresh()->wording_version)->toBe('2026-12-2');

    promiseOpen($video, 5000, promiseGiven())->assertOk();
    expect($open->refresh()->only(['status', 'wording_version']))->toBe(['status' => 'open', 'wording_version' => VideoPromises::VERSION]);
});

it('lets nobody go on under the promise of somebody else', function (): void {
    $first = VideoFixtures::onAdmin('CE');
    $video = VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null, 'uploaded_by' => $first->id]);
    $open = VideoFixtures::upload($video, 20_000_000, over: ['user_id' => $first->id, 'wording_version' => VideoPromises::VERSION, 'promised_at' => now()]);
    VideoFixtures::pieces($open, 1);
    promiseOpen($video, 20_000_000)->assertOk();

    $second = VideoFixtures::onAdmin('ADM');
    promiseOpen($video, 20_000_000)->assertStatus(422)->assertJsonPath('code', 'promises_missing');
    expect($open->refresh()->user_id)->toBe($first->id);
    promiseOpen($video, 20_000_000, promiseGiven())->assertOk();
    expect($open->refresh()->user_id)->toBe($second->id);
});

it('names the one who promised and sent the film, from the first piece to the published video', function (): void {
    Queue::fake();
    $film = pack('N', 24).'ftypisom'.pack('N', 512).'isommp41'.str_repeat('0123456789abcdef', 100);
    $first = VideoFixtures::onAdmin('CE');
    $video = VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null, 'uploaded_by' => $first->id]);
    $put = fn (): TestResponse => test()->call('PUT', "/admin/videos/{$video->id}/upload/1", [], [], [], [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/octet-stream', 'HTTP_CONTENT_SHA256' => hash('sha256', $film)], $film);
    $whole = fn (): TestResponse => VideoFixtures::send('POST', "/admin/videos/{$video->id}/upload/complete");
    promiseOpen($video, strlen($film), promiseGiven())->assertCreated();
    $put()->assertNoContent();

    // Somebody else cannot finish it under the promise of the first one, and sends nothing into it.
    $second = VideoFixtures::onAdmin('CE');
    $whole()->assertStatus(409)->assertJsonPath('code', 'upload_of_somebody_else');
    $put()->assertStatus(409)->assertJsonPath('code', 'upload_of_somebody_else');
    promiseOpen($video, strlen($film))->assertStatus(422);
    expect($video->refresh()->status)->toBe('draft');

    $this->clock->advance('1 minute');
    $promisedAt = $this->clock->now();
    promiseOpen($video, strlen($film), promiseGiven())->assertOk();
    $whole()->assertSuccessful();
    FilmFixtures::wholeWay(HealthVideoRun::query()->sole());

    $proof = HealthVideoStatement::query()->sole();
    expect($video->refresh()->status)->toBe('published')
        ->and($proof->only(['user_id', 'source_file_id', 'wording_version']))
        ->toBe(['user_id' => $second->id, 'source_file_id' => $video->source_file_id, 'wording_version' => VideoPromises::VERSION])
        ->and($proof->accepted_at)->toEqual($promisedAt);
});

// ---------------------------------------------------------------- A doctor's film: promised when it is sent

it('asks a doctor again for another film, and ties each promise to its film', function (): void {
    $doctor = VideoFixtures::doctor();
    VideoFixtures::onConsole($doctor);
    $video = VideoFixtures::video($doctor, 'ready');
    $old = $video->source_file_id;
    $send = fn (array $over = []): TestResponse => VideoFixtures::send('POST', "/console/videos/{$video->id}/submit", [...VideoVisits::promises($video->refresh()), ...$over]);

    $send(['wording_version' => '2026-12-2'])->assertStatus(409)->assertJsonPath('code', 'wording_changed');
    $send()->assertStatus(303);
    VideoFixtures::send('POST', "/console/videos/{$video->id}/take-back")->assertStatus(303);

    promiseAnotherFilm($video->refresh(), 'console');
    expect($video->refresh()->source_file_id)->toBeNull();
    Queue::fake();
    FilmFixtures::wholeWay(FilmFixtures::whole($video, 'the second film'));
    $new = $video->refresh()->source_file_id;
    expect($video->status)->toBe('ready')->and($new)->not->toBe($old);

    $this->clock->advance('1 minute');
    $send(['promises' => []])->assertStatus(422)->assertJsonPath('code', 'promises_missing');
    expect(HealthVideoStatement::query()->pluck('source_file_id')->all())->toBe([$old]);
    $send()->assertStatus(303);
    expect(HealthVideoStatement::query()->pluck('source_file_id')->all())->toEqualCanonicalizing([$old, $new]);
});
