<?php

declare(strict_types=1);

use Tests\Support\VideoFixtures;
use Tests\Support\VideoVisits;

/*
 * Until when a film on its way may go on, as its page says it (plan-WP-23 decisions 1 and 4): the same end as the server keeps.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $doctor = VideoFixtures::doctor();
    $this->video = VideoFixtures::withoutFilm($doctor);
    // Signed in anew for each look: hours go by here.
    $this->film = function () use ($doctor): array {
        VideoFixtures::onConsole($doctor);

        return VideoVisits::open("/console/videos/{$this->video->id}", 'console/videos/edit')['film'];
    };
});

it('says the end of an upload, and adds the time the film waits for room', function (): void {
    $upload = VideoFixtures::upload($this->video, over: ['expires_at' => $this->clock->now()->addHours(10)]);
    expect(($this->film)()['state'])->toBe('uploading')->and(($this->film)()['uploaded']['until'])->toBe('2027-01-15T16:00:00Z');

    $upload->update(['waiting_since' => $this->clock->now()]);
    $this->clock->advance('2 hours');
    expect(($this->film)()['uploaded']['until'])->toBe('2027-01-15T18:00:00Z');
});

it('shows no upload whose time is over, also before the job has come by', function (): void {
    VideoFixtures::upload($this->video, over: ['expires_at' => $this->clock->now()->addHour()]);
    $this->clock->advance('1 hour');
    expect(($this->film)())->toMatchArray(['state' => 'none', 'uploaded' => null]);
});

it('shows no upload that waited for room too long, as the server refuses its next piece', function (): void {
    VideoFixtures::upload($this->video, over: ['expires_at' => $this->clock->now()->addHours(48), 'waiting_since' => $this->clock->now()]);
    $this->clock->advance('47 hours');
    expect(($this->film)()['state'])->toBe('uploading');

    $this->clock->advance('1 hour');
    expect(($this->film)())->toMatchArray(['state' => 'none', 'uploaded' => null]);
    VideoFixtures::send('GET', "/console/videos/{$this->video->id}/upload")->assertNotFound();
    test()->call('PUT', "/console/videos/{$this->video->id}/upload/1", [], [], [], [
        'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/octet-stream', 'HTTP_CONTENT_SHA256' => hash('sha256', 'x')], 'x')
        ->assertStatus(409)->assertJsonPath('code', 'upload_ended');
});
