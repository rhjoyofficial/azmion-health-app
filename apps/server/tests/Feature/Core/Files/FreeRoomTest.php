<?php

declare(strict_types=1);

use App\Core\Files\FreeRoom;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/*
 * How much room the store and the folder of the films have left (plan-WP-23 decision 4). One question at a time is answered
 * wrongly here; the answer must then be "nobody knows", never a number.
 */

const FREE_ROOM_LINE = 'garage_local_disk_avail{volume="data"} ';

beforeEach(function (): void {
    $this->folder = sys_get_temp_dir().'/free-room-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists("{$this->folder}/in");
    config(['core.films.folder' => $this->folder, 'core.files.free_room' => ['metrics_url' => 'http://garage.test:3903/metrics', 'token' => 'only-for-metrics']]);
    Cache::flush();
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
});

function freeRoomAnswer(string $body, int $status = 200): void
{
    Http::fake(['garage.test:3903/*' => Http::response($body, $status)]);
}

it('reads the number of the store, with the token that opens nothing else', function (): void {
    freeRoomAnswer("# HELP garage_local_disk_avail x\ngarage_local_disk_avail{volume=\"metadata\"} 5\n".FREE_ROOM_LINE."4096\ngarage_local_disk_total{volume=\"data\"} 9\n");

    expect(app(FreeRoom::class)->bytes())->toBe(4096);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer only-for-metrics'));
});

it('takes the smaller of the two rooms', function (): void {
    freeRoomAnswer(FREE_ROOM_LINE."9.2e18\n");

    expect(app(FreeRoom::class)->bytes())->toBeLessThanOrEqual((int) disk_total_space("{$this->folder}/in"))->toBeGreaterThan(0);
});

it('knows nothing when the store gives no plain number', function (string $body, int $status): void {
    freeRoomAnswer($body, $status);

    expect(app(FreeRoom::class)->bytes())->toBeNull();
})->with([
    'nothing' => ['', 200],
    'no such line' => ["garage_local_disk_total{volume=\"data\"} 9\n", 200],
    'only the other disk' => ["garage_local_disk_avail{volume=\"metadata\"} 9\n", 200],
    'a word' => [FREE_ROOM_LINE."NaN\n", 200],
    'below nothing' => [FREE_ROOM_LINE."-5\n", 200],
    'twice' => [FREE_ROOM_LINE."5\n".FREE_ROOM_LINE."9\n", 200],
    'without the right' => [FREE_ROOM_LINE."5\n", 403],
    'another place' => [FREE_ROOM_LINE."5\n", 302],
]);

it('knows nothing when the store does not answer', function (): void {
    Http::fake(fn () => throw new ConnectionException('nobody there'));

    expect(app(FreeRoom::class)->bytes())->toBeNull();
});

it('knows nothing when the folder of the films is not there', function (): void {
    freeRoomAnswer(FREE_ROOM_LINE."4096\n");
    config(['core.films.folder' => $this->folder.'-gone']);

    expect(app(FreeRoom::class)->bytes())->toBeNull();
});

it('keeps an answer a minute, and "nobody knows" only a few seconds', function (): void {
    Http::fake(['garage.test:3903/*' => Http::sequence()->push(FREE_ROOM_LINE."4096\n")->push('', 500)->push(FREE_ROOM_LINE."2048\n")]);
    $room = app(FreeRoom::class);

    expect([$room->bytes(), $room->bytes()])->toBe([4096, 4096]);
    $this->travel(61)->seconds();
    expect([$room->bytes(), $room->bytes()])->toBe([null, null]);
    $this->travel(11)->seconds();
    expect($room->bytes())->toBe(2048);
});
