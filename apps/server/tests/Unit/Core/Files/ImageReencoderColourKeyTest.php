<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;

/*
 * The colour key of a PNG (tRNS on a grey, true-colour or palette picture): one value counts as see-through although the pixels
 * hold a colour. GD forgets the key of a true-colour picture when it SCALES, so what nobody saw stood in the stored picture. And
 * it compares fewer bits than the file has, so with a 16-bit key it hides pixels a person sees.
 */

function ckyChunk(string $type, string $data = ''): string
{
    return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
}

/**
 * 80 x 40: the left half is $key, the right half $other.
 *
 * @param  list<int>  $key  the samples of a pixel
 * @param  list<int>  $other
 */
function ckyPng(int $colourType, int $depth, array $key, array $other, string $trns, string $palette = ''): string
{
    $bits = fn (array $samples): string => implode('', array_map(fn (int $sample): string => str_pad(decbin($sample), $depth, '0', STR_PAD_LEFT), $samples));
    $row = "\0".implode('', array_map(fn (string $byte): string => chr((int) bindec($byte)), str_split(str_repeat($bits($key), 40).str_repeat($bits($other), 40), 8)));

    return "\x89PNG\r\n\x1A\n".ckyChunk('IHDR', pack('NNCCCCC', 80, 40, $depth, $colourType, 0, 0, 0)).($palette === '' ? '' : ckyChunk('PLTE', $palette))
        .ckyChunk('tRNS', $trns).ckyChunk('IDAT', (string) gzcompress(str_repeat($row, 40))).ckyChunk('IEND');
}

/** @return list<int> red, green, blue, alpha */
function ckyColour(string $bytes, float $part): array
{
    $image = imagecreatefromstring($bytes);
    if ($image === false) {
        throw new RuntimeException('ckyColour: not a picture');
    }

    return array_values(imagecolorsforindex($image, (int) imagecolorat($image, (int) (imagesx($image) * $part), 5)));
}

dataset('pictures with a colour key', [
    'grey, 1 bit' => [fn (): string => ckyPng(0, 1, [1], [0], pack('n', 1)), [0, 0, 0, 0]],
    'grey, 4 bit' => [fn (): string => ckyPng(0, 4, [5], [2], pack('n', 5)), [34, 34, 34, 0]],
    'grey, 8 bit' => [fn (): string => ckyPng(0, 8, [90], [40], pack('n', 90)), [40, 40, 40, 0]],
    'colour, 8 bit' => [fn (): string => ckyPng(2, 8, [200, 0, 0], [20, 30, 40], pack('nnn', 200, 0, 0)), [20, 30, 40, 0]],
    'palette, one colour see-through' => [fn (): string => ckyPng(3, 8, [0], [1], "\0", "\xC8\0\0\x14\x1E\x28"), [20, 30, 40, 0]],
]);

it('lays the keyed colour on white, as large as it came and made smaller', function (Closure $png, array $seen, ?int $side): void {
    $out = (new ImageReencoder)->reencode($png(), $side === null ? new ImageLimits(onWhite: true) : new ImageLimits(maxSide: $side, downscale: true, onWhite: true));

    expect($out->width)->toBe($side ?? 80)
        ->and(ckyColour($out->bytes, 0.2))->toBe([255, 255, 255, 0])
        ->and(ckyColour($out->bytes, 0.8))->toBe($seen);
})->with('pictures with a colour key')->with(['as large as it came' => [null], 'made smaller' => [40]]);

it('keeps the keyed colour see-through for a logo, and no colour under it', function (Closure $png, array $seen, ?int $side): void {
    $out = (new ImageReencoder)->reencode($png(), $side === null ? new ImageLimits : new ImageLimits(maxSide: $side, downscale: true));

    expect($out->width)->toBe($side ?? 80)
        ->and(ckyColour($out->bytes, 0.2))->toBe([0, 0, 0, 127])
        ->and(ckyColour($out->bytes, 0.8))->toBe($seen);
})->with('pictures with a colour key')->with(['as large as it came' => [null], 'made smaller' => [40]]);

it('refuses a key that GD does not compare whole', function (Closure $png): void {
    $reason = 'accepted';
    try {
        (new ImageReencoder)->reencode($png(), new ImageLimits(onWhite: true));
    } catch (FileRefused $refused) {
        $reason = $refused->reason;
    }

    expect($reason)->toBe('image_unreadable');
})->with([
    // The right half differs from the key in its low byte only: seen by a person, see-through for GD.
    'grey, 16 bit' => [fn (): string => ckyPng(0, 16, [0x5A10], [0x5A80], pack('n', 0x5A10))],
    'colour, 16 bit' => [fn (): string => ckyPng(2, 16, [0xC810, 0, 0], [0xC880, 0, 0], pack('nnn', 0xC810, 0, 0))],
    // Other readers look at the low bits of the key and hide the left half; GD sees a value no pixel has and shows it.
    'grey, 4 bit, a key above 4 bits' => [fn (): string => ckyPng(0, 4, [5], [2], pack('n', 0x15))],
    'grey, 8 bit, a key above 8 bits' => [fn (): string => ckyPng(0, 8, [90], [40], pack('n', 0x015A))],
    'colour, 8 bit, a key above 8 bits' => [fn (): string => ckyPng(2, 8, [200, 0, 0], [20, 30, 40], pack('nnn', 200, 0, 0x0100))],
]);

it('still takes a 16-bit picture without a key', function (): void {
    $keyed = ckyPng(2, 16, [0xC810, 0, 0], [0x1400, 0x1E00, 0x2800], pack('nnn', 0, 0, 0));
    $plain = str_replace(ckyChunk('tRNS', pack('nnn', 0, 0, 0)), '', $keyed);

    expect(ckyColour((new ImageReencoder)->reencode($plain, new ImageLimits(onWhite: true))->bytes, 0.8))->toBe([20, 30, 40, 0]);
});
