<?php

declare(strict_types=1);

use App\Core\Files\FileUnavailable;
use App\Core\Files\PieceCipher;

/*
 * Sealing a recording in pieces of 1 MB (plan-WP-16 decision 28): each piece opens alone, and none can be changed, moved, taken
 * from another file or left out.
 */

const SEALED_MB = 1048576;

/** What a sealed piece of 1 MB takes in the storage: nonce, bytes, seal. */
const SEALED_PIECE = SEALED_MB + 40;

/** @return resource */
function pieceStream(string $bytes)
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

function pieceSeal(string $plain, string $key, string $fileId): string
{
    $out = fopen('php://memory', 'w+b');
    PieceCipher::encrypt(pieceStream($plain), $out, $key, $fileId, strlen($plain));
    rewind($out);

    return (string) stream_get_contents($out);
}

function pieceOpen(string $sealed, string $key, string $fileId, int $size): string
{
    return implode('', iterator_to_array(PieceCipher::decrypt(pieceStream($sealed), $key, $fileId, $size), false));
}

/** The bytes $first to $last, opened from nothing but the part of the object they need. */
function pieceRange(string $sealed, string $key, string $fileId, int $size, int $first, int $last): string
{
    [$from, $to] = PieceCipher::objectRange($size, $first, $last);

    return PieceCipher::open(substr($sealed, $from, $to - $from + 1), $key, $fileId, $size, $first, $last);
}

beforeEach(function (): void {
    $this->key = PieceCipher::newKey();
    $this->fileId = '0193f2a0-0000-7000-8000-0000000000aa';
});

it('opens what it sealed, for nothing, a byte, and around the edge of a piece', function (int $size): void {
    $plain = $size === 0 ? '' : random_bytes($size);
    $sealed = pieceSeal($plain, $this->key, $this->fileId);

    expect(pieceOpen($sealed, $this->key, $this->fileId, $size) === $plain)->toBeTrue()
        ->and(strlen($sealed))->toBe(4 + $size + 40 * max(1, (int) ceil($size / SEALED_MB)))
        ->and($sealed)->toStartWith('BHP1');
})->with([0, 1, SEALED_MB - 1, SEALED_MB, SEALED_MB + 1, 2_500_000]);

it('leaves no word of a sound or film file readable, and two seals of the same file differ', function (): void {
    $plain = 'OggS'.str_repeat('OpusHead ftypisom moov ', 60_000);
    $first = pieceSeal($plain, $this->key, $this->fileId);

    foreach (['OggS', 'OpusHead', 'ftyp', 'moov'] as $word) {
        expect(str_contains($first, $word))->toBeFalse();
    }
    expect($first === pieceSeal($plain, $this->key, $this->fileId))->toBeFalse();
});

it('refuses one changed, moved, missing or added piece, a wrong key and another file', function (Closure $spoil): void {
    $size = 2_500_000;
    $sealed = pieceSeal(random_bytes($size), $this->key, $this->fileId);
    [$bytes, $key, $fileId, $says] = [...$spoil($sealed, $this->key, $this->fileId), null, null, null];

    expect(fn () => pieceOpen($bytes, $key ?? $this->key, $fileId ?? $this->fileId, $says ?? $size))->toThrow(FileUnavailable::class);
})->with([
    'a changed byte in the middle' => [fn (string $s): array => [substr_replace($s, chr(ord($s[SEALED_PIECE + 500]) ^ 1), SEALED_PIECE + 500, 1)]],
    'a changed nonce' => [fn (string $s): array => [substr_replace($s, chr(ord($s[5]) ^ 1), 5, 1)]],
    'two pieces changed places' => [fn (string $s): array => [substr($s, 0, 4).substr($s, 4 + SEALED_PIECE, SEALED_PIECE).substr($s, 4, SEALED_PIECE).substr($s, 4 + 2 * SEALED_PIECE)]],
    'a piece twice' => [fn (string $s): array => [substr($s, 0, 4 + SEALED_PIECE).substr($s, 4)]],
    'the middle piece missing' => [fn (string $s): array => [substr($s, 0, 4 + SEALED_PIECE).substr($s, 4 + 2 * SEALED_PIECE)]],
    'the last piece missing' => [fn (string $s): array => [substr($s, 0, 4 + 2 * SEALED_PIECE)]],
    'the last piece missing, and the row says so too' => [fn (string $s): array => [substr($s, 0, 4 + 2 * SEALED_PIECE), null, null, 2 * SEALED_MB]],
    'the end cut' => [fn (string $s): array => [substr($s, 0, -1)]],
    'a byte more' => [fn (string $s): array => [$s.'x']],
    'a wrong key' => [fn (string $s): array => [$s, PieceCipher::newKey()]],
    'the object of another file' => [fn (string $s, string $k): array => [$s, $k, '0193f2a0-0000-7000-8000-0000000000bb']],
    'not a sealed file' => [fn (string $s): array => ['OggS'.substr($s, 4)]],
]);

it('opens a range from the pieces it touches and needs no other byte', function (int $first, int $last, int $pieces): void {
    $size = 2_500_000;
    $plain = random_bytes($size);
    $sealed = pieceSeal($plain, $this->key, $this->fileId);
    [$from, $to] = PieceCipher::objectRange($size, $first, $last);

    expect(pieceRange($sealed, $this->key, $this->fileId, $size, $first, $last) === substr($plain, $first, $last - $first + 1))->toBeTrue()
        ->and($to)->toBeLessThan(strlen($sealed))
        ->and($to - $from + 1)->toBeLessThanOrEqual($pieces * SEALED_PIECE);
})->with([
    'the first two bytes' => [0, 1, 1],
    'exactly the first piece' => [0, SEALED_MB - 1, 1],
    'over an edge' => [SEALED_MB - 1, SEALED_MB, 2],
    '1 MB from the middle of a piece' => [500_000, 500_000 + SEALED_MB - 1, 2],
    'the last byte' => [2_499_999, 2_499_999, 1],
    'all' => [0, 2_499_999, 3],
]);

it('refuses a range whose piece is changed, comes from another place, or is short', function (Closure $part): void {
    $size = 2_500_000;
    $sealed = pieceSeal(random_bytes($size), $this->key, $this->fileId);
    [$from, $to] = PieceCipher::objectRange($size, SEALED_MB, SEALED_MB + 9);
    $piece = substr($sealed, $from, $to - $from + 1);

    expect(fn () => PieceCipher::open($part($piece, $sealed), $this->key, $this->fileId, $size, SEALED_MB, SEALED_MB + 9))->toThrow(FileUnavailable::class);
})->with([
    'changed' => [fn (string $piece): string => substr_replace($piece, chr(ord($piece[900_000]) ^ 1), 900_000, 1)],
    'the first piece in its place' => [fn (string $piece, string $sealed): string => substr($sealed, 4, SEALED_PIECE)],
    'short' => [fn (string $piece): string => substr($piece, 0, -1)],
    'nothing' => [fn (): string => ''],
]);

it('refuses a stream that is shorter or longer than it was told', function (int $says): void {
    $out = fopen('php://memory', 'w+b');

    expect(fn () => PieceCipher::encrypt(pieceStream('0123456789'), $out, $this->key, $this->fileId, $says))->toThrow(RuntimeException::class);
})->with([9, 11]);

it('holds a few MB of a film of 60 MB in memory, never the film', function (): void {
    $plain = tmpfile();
    for ($i = 0; $i < 60; $i++) {
        fwrite($plain, random_bytes(SEALED_MB));
    }
    rewind($plain);
    $sealed = tmpfile();
    $before = memory_get_usage();
    memory_reset_peak_usage();

    PieceCipher::encrypt($plain, $sealed, $this->key, $this->fileId, 60 * SEALED_MB);
    rewind($sealed);
    $bytes = 0;
    foreach (PieceCipher::decrypt($sealed, $this->key, $this->fileId, 60 * SEALED_MB) as $piece) {
        $bytes += strlen($piece);
    }

    expect($bytes)->toBe(60 * SEALED_MB)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(8 * SEALED_MB);
});
