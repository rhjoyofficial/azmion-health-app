<?php

declare(strict_types=1);

use App\Core\Files\EnvelopeCipher;
use App\Core\Files\FileUnavailable;

/** @return resource */
function envelopeStream(string $bytes)
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

function envelopeSeal(string $plain, string $key, string $fileId): string
{
    $out = fopen('php://memory', 'w+b');
    EnvelopeCipher::encrypt(envelopeStream($plain), $out, $key, $fileId);
    rewind($out);

    return (string) stream_get_contents($out);
}

function envelopeOpen(string $sealed, string $key, string $fileId): string
{
    return implode('', iterator_to_array(EnvelopeCipher::decrypt(envelopeStream($sealed), $key, $fileId), false));
}

beforeEach(function (): void {
    $this->key = EnvelopeCipher::newKey();
    $this->fileId = '0193f2a0-0000-7000-8000-0000000000aa';
});

it('opens what it sealed, for empty, small, exact-chunk and multi-chunk content', function (int $size): void {
    $plain = $size === 0 ? '' : random_bytes($size);
    $sealed = envelopeSeal($plain, $this->key, $this->fileId);

    expect(envelopeOpen($sealed, $this->key, $this->fileId))->toBe($plain)
        ->and($sealed)->toStartWith('BHF1');
})->with([0, 1, 65536, 65537, 200_000]);

it('never holds the plain text in the sealed object, and two seals of the same text differ', function (): void {
    $plain = str_repeat('Diagnosis: type 2 diabetes. ', 5000);
    $first = envelopeSeal($plain, $this->key, $this->fileId);
    $second = envelopeSeal($plain, $this->key, $this->fileId);

    expect($first)->not->toContain('Diagnosis')
        ->and($first)->not->toBe($second);
});

it('refuses a changed byte, a cut-off object, extra bytes, a wrong key and another file id', function (Closure $spoil, string $why): void {
    $sealed = envelopeSeal(random_bytes(150_000), $this->key, $this->fileId);
    [$bytes, $key, $fileId] = $spoil($sealed, $this->key, $this->fileId);

    expect(fn () => envelopeOpen($bytes, $key, $fileId))->toThrow(FileUnavailable::class, $why);
})->with([
    'flipped byte' => [fn (string $s, string $k, string $f) => [substr_replace($s, chr(ord($s[100]) ^ 1), 100, 1), $k, $f], 'authentication'],
    'last chunk cut off' => [fn (string $s, string $k, string $f) => [substr($s, 0, 28 + 2 * (65536 + 17)), $k, $f], 'cut off'],
    'bytes appended' => [fn (string $s, string $k, string $f) => [$s.'x', $k, $f], 'authentication'],
    'wrong key' => [fn (string $s, string $k, string $f) => [$s, EnvelopeCipher::newKey(), $f], 'authentication'],
    'other file id' => [fn (string $s, string $k, string $f) => [$s, $k, '0193f2a0-0000-7000-8000-0000000000bb'], 'authentication'],
    'not an envelope' => [fn (string $s, string $k, string $f) => ['%PDF-1.7 plain', $k, $f], 'not an envelope'],
]);

it('refuses bytes after a full-size last chunk', function (): void {
    // 2 x 64 KiB: the last chunk is full, so the extra byte is read only after the FINAL tag.
    $sealed = envelopeSeal(random_bytes(131072), $this->key, $this->fileId);

    expect(fn () => envelopeOpen($sealed.'x', $this->key, $this->fileId))->toThrow(FileUnavailable::class, 'after the last chunk');
});
