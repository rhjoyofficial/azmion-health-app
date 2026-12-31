<?php

declare(strict_types=1);

use App\Core\Crypto\WatchMac;
use App\Modules\Education\Jobs\CountViewsJob;
use App\Modules\Education\Models\HealthVideoEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\VideoFixtures;

/*
 * We count views, not people (plan-WP-23 decisions 21 and 22): one line a day for each person, kind and video, with nobody's id in
 * it, and one number a day that never shrinks.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    $this->video = VideoFixtures::approved($this->doctor);
    $this->patient = VideoFixtures::onApp();
    $this->watch = fn (string $what = 'play', array $body = []) => VideoFixtures::send('POST', "/app/videos/{$this->video->id}/{$what}", $body);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** @return array<string, int> kind => rows */
function viewRows(): array
{
    return DB::table('health_video_events')->groupBy('event')->orderBy('event')->selectRaw('event, count(*) AS n')->pluck('n', 'event')->all();
}

it('counts one person once a day, however often the film is started', function (): void {
    ($this->watch)()->assertOk();
    ($this->watch)()->assertOk();
    expect(viewRows())->toBe(['play' => 1]);

    VideoFixtures::onApp();
    ($this->watch)()->assertOk();
    expect(viewRows())->toBe(['play' => 2]);
});

it('begins a new day at midnight in Dhaka', function (): void {
    // 23:59 in Dhaka.
    $this->clock->set('2027-01-15 17:59:00');
    VideoFixtures::onApp($this->patient);
    ($this->watch)()->assertOk();
    $this->clock->advance('2 minutes');
    VideoFixtures::onApp($this->patient);
    ($this->watch)()->assertOk();

    expect(viewRows())->toBe(['play' => 2]);
});

it('counts "watched to the end" beside the start, once a day', function (): void {
    ($this->watch)()->assertOk();
    ($this->watch)('complete', ['quality' => 'low_data'])->assertNoContent();
    ($this->watch)('complete', ['quality' => 'low_data'])->assertNoContent();
    expect(viewRows())->toBe(['complete' => 1, 'play' => 1]);

    ($this->watch)('complete', ['quality' => 'huge'])->assertStatus(422);
});

it('writes which version and which surface, and nobody', function (): void {
    ($this->watch)('play', ['quality' => 'low_data'])->assertOk();
    $row = HealthVideoEvent::query()->sole();
    $all = json_encode($row->getAttributes(), JSON_THROW_ON_ERROR);

    expect([$row->event, $row->low_data, $row->surface, $row->user_id])->toBe(['play', true, 'patient_web', null])
        ->and($row->occurred_at->equalTo($this->clock->now()))->toBeTrue()
        ->and($all)->not->toContain($this->patient->id);
});

it('asks the cache under a code that names nobody and changes with every part', function (): void {
    $code = WatchMac::of('play', $this->patient->id, $this->video->id, '2027-01-15');

    expect($code)->toMatch('/\A[0-9a-f]{64}\z/')->not->toContain($this->patient->id)
        ->and(array_unique([
            $code,
            WatchMac::of('complete', $this->patient->id, $this->video->id, '2027-01-15'),
            WatchMac::of('play', $this->video->id, $this->patient->id, '2027-01-15'),
            WatchMac::of('play', $this->patient->id, $this->video->id, '2027-01-16'),
            hash('sha256', "play\x1f{$this->patient->id}\x1f{$this->video->id}\x1f2027-01-15"),
        ]))->toHaveCount(5)
        ->and(Cache::has("health-video-watch:{$code}"))->toBeFalse();
    ($this->watch)()->assertOk();
    expect(Cache::has("health-video-watch:{$code}"))->toBeTrue();
});

it('counts twice when the cache was lost, and breaks nothing', function (): void {
    ($this->watch)()->assertOk();
    Cache::forget('health-video-watch:'.WatchMac::of('play', $this->patient->id, $this->video->id, '2027-01-15'));
    ($this->watch)()->assertOk();

    expect(viewRows())->toBe(['play' => 2]);
});

it('writes the days before today as numbers, gives the same number again, and leaves the page of the video as it was', function (): void {
    $version = VideoFixtures::version($this->video);
    foreach (['2027-01-13 19:00:00+00', '2027-01-14 05:00:00+00', '2027-01-14 17:59:59+00', '2027-01-14 18:00:00+00'] as $at) {
        HealthVideoEvent::factory()->create(['video_id' => $this->video->id, 'occurred_at' => $at]);
    }
    HealthVideoEvent::factory()->create(['video_id' => $this->video->id, 'event' => 'complete', 'occurred_at' => '2027-01-14 05:00:00+00']);
    $numbers = fn (): array => DB::table('daily_metrics')->where('metric', 'video_plays')->orderBy('day')->get(['day', 'dimension', 'value'])
        ->map(fn ($row): array => [(string) $row->day, $row->dimension, (int) $row->value])->all();

    app()->call([new CountViewsJob, 'handle']);
    expect($numbers())->toBe([['2027-01-14', $this->video->id, 3]])
        ->and($this->video->refresh()->play_count)->toBe(3)
        ->and(VideoFixtures::version($this->video))->toBe($version);

    app()->call([new CountViewsJob, 'handle']);
    expect($numbers())->toHaveCount(1)->and($this->video->refresh()->play_count)->toBe(3);

    // The next night adds the day that was still running.
    $this->clock->advance('1 day');
    app()->call([new CountViewsJob, 'handle']);
    expect($numbers())->toHaveCount(2)->and($this->video->refresh()->play_count)->toBe(4);
});

it('goes on from the days it wrote: a deleted month does not make the number smaller', function (): void {
    DB::table('daily_metrics')->insert(['day' => '2026-02-01', 'metric' => 'video_plays', 'dimension' => $this->video->id, 'value' => 100]);
    HealthVideoEvent::factory()->create(['video_id' => $this->video->id, 'occurred_at' => '2027-01-14 05:00:00+00']);
    app()->call([new CountViewsJob, 'handle']);

    expect($this->video->refresh()->play_count)->toBe(101);
});
