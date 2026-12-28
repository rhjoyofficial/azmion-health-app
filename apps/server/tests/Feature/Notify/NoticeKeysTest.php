<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Notify\NoticeKeys;
use App\Core\Time\TestClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * A key says "this was told already" and nothing else (plan-WP-15 decision 3): the template stands in clear, the booking, the
 * login or the number only as a keyed hash. So it can stay after an erasure and leads to nobody.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->keys = app(NoticeKeys::class);
});

it('is taken once, and can be freed', function (): void {
    $about = 'booking.confirmed:'.Str::uuid7().':sms';
    $key = $this->keys->claim($about);

    expect($key)->toBeString()->and($this->keys->claim($about))->toBeNull()->and($this->keys->claim($about.':other'))->toBeString();

    $this->keys->free((string) $key);
    expect($this->keys->claim($about))->toBe($key);
});

it('holds no id and no number, only the template and a hash with our own secret', function (string $rest): void {
    $key = (string) $this->keys->claim("alarm.round:{$rest}");

    expect($key)->toMatch('/\Aalarm\.round:[0-9a-f]{64}\z/')->not->toContain($rest)
        ->and($key)->not->toContain(hash('sha256', $rest))->not->toContain(hash('sha256', "alarm.round:{$rest}"))
        ->and(DB::table('notice_keys')->pluck('key')->all())->toBe([$key]);
})->with(['a number' => ['+8801711000099'], 'ids' => ['0193b3a0-7c4e-7a1b-9c3d-00000000c0d1:0193b3a0-7c4e-7a1b-9c3d-00000000c0d2']]);

it('is another one with another secret, so a copy of the database cannot be guessed at', function (): void {
    $one = $this->keys->claim('alarm.round:+8801711000099');
    config(['core.blind_index.key' => str_repeat('another secret ', 4)]);

    expect($this->keys->claim('alarm.round:+8801711000099'))->toBeString()->not->toBe($one)
        ->and($one)->not->toContain(bin2hex(BlindIndex::of(BlindIndex::PHONE, '+8801711000099')));
});

it('is refused without a template word in front', function (string $once): void {
    expect(fn () => $this->keys->claim($once))->toThrow(InvalidArgumentException::class);
})->with(['0193b3a0-7c4e-7a1b-9c3d-00000000c0d1', '+8801711000099:sms', 'booking.confirmed', 'booking.confirmed:', '']);
