<?php

declare(strict_types=1);

use App\Modules\Education\Support\FilmCutterCheck;
use App\Modules\Education\Support\FilmRoom;
use App\Modules\Education\Support\StorageRoomCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\Support\SignUpFixtures;
use Tests\Support\VideoFixtures;

/*
 * The floor of free room (plan-WP-23 decision 4): no film is taken when afterwards less than videos.min_free_gb would be left, and
 * none when nobody knows.
 */

const FILM_GB = 1024 ** 3;

beforeEach(function (): void {
    VideoFixtures::boot();
    $this->room = app(FilmRoom::class);
    $this->doctor = VideoFixtures::doctor();
    // Films stop before the recordings of calls do (RecordingFloorBelowVideoFloor), so the floor of the recordings goes down first.
    SignUpFixtures::setting('recordings.min_free_gb', 5);
    SignUpFixtures::setting('videos.min_free_gb', 10);
});

afterEach(function (): void {
    File::deleteDirectory(config()->string('core.films.folder'));
});

/** What the store has beside the floor of 10 GB. */
function filmRoomBeside(int $bytes): void
{
    VideoFixtures::freeRoom(10 * FILM_GB + $bytes);
}

it('takes a film when three times its size fits above the floor, and not one byte more', function (): void {
    filmRoomBeside(3000);
    DB::transaction(fn () => $this->room->assertTakes(1000));
    expect(VideoFixtures::refusal(fn () => DB::transaction(fn () => $this->room->assertTakes(1001))))->toBe('storage_low');
});

it('counts what open uploads may still bring, without the pieces that are there and without the own upload', function (): void {
    $upload = VideoFixtures::upload(VideoFixtures::withoutFilm($this->doctor), 1000, over: ['piece_bytes' => 400]);
    VideoFixtures::pieces($upload, 1);
    VideoFixtures::upload(VideoFixtures::withoutFilm($this->doctor), 5000, 'ended', ['piece_bytes' => 400]);
    VideoFixtures::upload(VideoFixtures::withoutFilm($this->doctor), 5000, 'complete', ['piece_bytes' => 400]);

    filmRoomBeside(3600);
    DB::transaction(fn () => $this->room->assertTakes(1000));
    filmRoomBeside(3599);
    expect(VideoFixtures::refusal(fn () => DB::transaction(fn () => $this->room->assertTakes(1000))))->toBe('storage_low');
    DB::transaction(fn () => $this->room->assertTakes(1000, $upload->id));
});

it('takes nothing when nobody knows the room, and does not call that above the floor', function (): void {
    VideoFixtures::freeRoom(null);

    expect(VideoFixtures::refusal(fn () => DB::transaction(fn () => $this->room->assertTakes(1))))->toBe('storage_low')
        ->and($this->room->isAboveFloor())->toBeFalse();
});

it('asks and opens under one lock, so it must stand in a transaction', function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    try {
        expect(fn () => $this->room->assertTakes(1))->toThrow(LogicException::class);
    } finally {
        DB::beginTransaction();
    }
});

it('says for a piece only whether the room itself is above the floor', function (): void {
    VideoFixtures::upload(VideoFixtures::withoutFilm($this->doctor), 900_000);
    filmRoomBeside(0);
    expect($this->room->isAboveFloor())->toBeTrue();
    filmRoomBeside(-1);
    expect($this->room->isAboveFloor())->toBeFalse();
});

it('turns the health page red below the floor and when nobody knows, and warns below twice the floor', function (): void {
    Log::spy();
    $check = app(StorageRoomCheck::class);
    expect($check->name())->toBe('film_room');

    VideoFixtures::freeRoom(20 * FILM_GB);
    $check->run();
    Log::shouldNotHaveReceived('warning');

    VideoFixtures::freeRoom(20 * FILM_GB - 1);
    $check->run();
    Log::shouldHaveReceived('warning')->once();

    foreach ([10 * FILM_GB - 1, null] as $bytes) {
        VideoFixtures::freeRoom($bytes);
        expect(fn () => $check->run())->toThrow(RuntimeException::class);
    }
});

it('turns the health page red when a film waits ten minutes and the cutter gives no sign', function (): void {
    $check = app(FilmCutterCheck::class);
    expect($check->name())->toBe('film_cutter');
    $check->run();

    $run = VideoFixtures::run(VideoFixtures::video($this->doctor, 'processing'));
    $check->run();

    DB::table('health_video_runs')->where('id', $run->id)->update(['updated_at' => now()->subMinutes(11)]);
    expect(fn () => $check->run())->toThrow(RuntimeException::class);

    // The cutter is there and has nothing to do: the next minute takes the film.
    $idle = VideoFixtures::folder('signs').'/idle';
    touch($idle, now()->getTimestamp());
    $check->run();
    touch($idle, now()->subMinutes(2)->getTimestamp());
    expect(fn () => $check->run())->toThrow(RuntimeException::class);

    // Another film is being cut: this one waits its turn.
    VideoFixtures::run(VideoFixtures::video($this->doctor, 'processing'), 'cutting');
    $check->run();
});
