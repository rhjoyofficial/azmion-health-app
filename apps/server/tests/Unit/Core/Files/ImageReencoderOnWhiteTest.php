<?php

declare(strict_types=1);

use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;

/*
 * `onWhite` of ImageLimits: the caller wants what a person sees and nothing under it. The default stays as it was: a logo keeps
 * its see-through parts (ImageReencoderTest).
 */

/** @param Closure(GdImage): void $draw */
function rowPng(GdImage $image, Closure $draw): string
{
    $draw($image);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/** @return list<int> red, green, blue, alpha */
function rowColour(string $bytes, int $x, int $y): array
{
    $image = imagecreatefromstring($bytes);
    if ($image === false) {
        throw new RuntimeException('rowColour: not a picture');
    }

    return array_values(imagecolorsforindex($image, (int) imagecolorat($image, $x, $y)));
}

/** Left half red and fully see-through, right half black and half see-through. */
function rowTrueColour(): string
{
    $image = imagecreatetruecolor(200, 100);
    imagealphablending($image, false);
    imagesavealpha($image, true);

    return rowPng($image, function (GdImage $image): void {
        imagefilledrectangle($image, 0, 0, 99, 99, (int) imagecolorallocatealpha($image, 200, 10, 10, 127));
        imagefilledrectangle($image, 100, 0, 199, 99, (int) imagecolorallocatealpha($image, 0, 0, 0, 64));
    });
}

it('lays a PNG on white: nothing see-through is left and no colour under it', function (bool $smaller): void {
    $limits = $smaller ? new ImageLimits(maxSide: 100, downscale: true, onWhite: true) : new ImageLimits(onWhite: true);

    $out = (new ImageReencoder)->reencode(rowTrueColour(), $limits);

    [$red, $green, $blue, $alpha] = rowColour($out->bytes, intdiv($out->width * 3, 4), 20);
    expect($out->mime)->toBe('image/png')
        ->and($out->width)->toBe($smaller ? 100 : 200)
        ->and(rowColour($out->bytes, 10, 20))->toBe([255, 255, 255, 0])
        ->and($alpha)->toBe(0)
        // Half black on white: grey, as a person sees it.
        ->and([$red, $green, $blue])->each->toBeBetween(120, 135)
        // Colour type 2: the file has no alpha channel at all.
        ->and(ord($out->bytes[25]))->toBe(2);
})->with(['as large as it came' => false, 'made smaller' => true]);

it('lays a palette PNG with a see-through colour on white', function (): void {
    $png = rowPng(imagecreate(20, 20), function (GdImage $image): void {
        $clear = (int) imagecolorallocate($image, 0, 255, 0);
        $solid = (int) imagecolorallocate($image, 120, 60, 30);
        imagefill($image, 0, 0, $clear);
        imagefilledrectangle($image, 10, 10, 19, 19, $solid);
        imagecolortransparent($image, $clear);
    });

    $out = (new ImageReencoder)->reencode($png, new ImageLimits(onWhite: true))->bytes;

    expect(rowColour($out, 2, 2))->toBe([255, 255, 255, 0])
        ->and(rowColour($out, 15, 15))->toBe([120, 60, 30, 0]);
});

it('keeps the see-through parts for everybody who does not ask for white', function (): void {
    $out = (new ImageReencoder)->reencode(rowTrueColour(), new ImageLimits)->bytes;

    expect(rowColour($out, 10, 20)[3])->toBe(127)->and(rowColour($out, 150, 20)[3])->toBe(64);
});
