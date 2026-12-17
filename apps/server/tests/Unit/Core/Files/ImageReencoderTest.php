<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\ReencodedImage;

/*
 * ImageReencoder (shared base of WP-08 and WP-09, piece 2; plan-WP-09 "Shared base" and review R20): an uploaded
 * JPEG or PNG is decoded and written again from its pixels only. The size is read from the header and checked
 * against the caller's limits BEFORE any pixel is allocated; the EXIF orientation is applied before the metadata
 * goes; nothing but pixels survives (no EXIF, GPS, text chunk, comment or bytes after the image end).
 *
 * Every image here is made in the test, so no binary file sits in the repo.
 */

/** A PNG made by GD. $paint gets the image (true colour, alpha kept). */
function reencoderPng(int $width, int $height, ?Closure $paint = null): string
{
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 10, 20, 30, 0));
    if ($paint !== null) {
        $paint($image);
    }
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function reencoderPngChunk(string $type, string $data): string
{
    return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
}

/** A PNG that only DECLARES its size: a correct header, then pixel data that is not there. */
function reencoderHeaderOnlyPng(int $width, int $height): string
{
    return "\x89PNG\r\n\x1A\n"
        .reencoderPngChunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
        .reencoderPngChunk('IDAT', 'not-real-pixel-data')
        .reencoderPngChunk('IEND', '');
}

/** @return list<string> the chunk types of a PNG, in file order; 'TAIL' when bytes follow IEND */
function reencoderPngChunks(string $png): array
{
    $types = [];
    $at = 8;
    while ($at + 8 <= strlen($png)) {
        $length = unpack('N', substr($png, $at, 4));
        $type = substr($png, $at + 4, 4);
        $types[] = $type;
        $at += 12 + (is_array($length) ? (int) $length[1] : 0);
        if ($type === 'IEND') {
            break;
        }
    }
    if ($at < strlen($png)) {
        $types[] = 'TAIL';
    }

    return $types;
}

/** @return list<string> the marker bytes (hex) of a JPEG from the start to the start of scan (SOS, "da") */
function reencoderJpegMarkers(string $jpeg): array
{
    $markers = [];
    $at = 2;
    while ($at + 4 <= strlen($jpeg) && $jpeg[$at] === "\xFF") {
        $marker = bin2hex($jpeg[$at + 1]);
        $markers[] = $marker;
        if ($marker === 'da') {
            break;
        }
        $length = unpack('n', substr($jpeg, $at + 2, 2));
        $at += 2 + (is_array($length) ? (int) $length[1] : 0);
    }

    return $markers;
}

/** An EXIF block (APP1) with an orientation and a text tag, the way a phone camera writes one. */
function reencoderExifSegment(int $orientation, string $description): string
{
    $text = $description."\0";
    $entries = 2;
    $dataOffset = 8 + 2 + $entries * 12 + 4;
    $tiff = "MM\x00\x2A".pack('N', 8)
        .pack('n', $entries)
        .pack('nnNN', 0x010E, 2, strlen($text), $dataOffset)   // ImageDescription, ASCII
        .pack('nnNnn', 0x0112, 3, 1, $orientation, 0)          // Orientation, SHORT
        .pack('N', 0)
        .$text;
    $payload = "Exif\0\0".$tiff;

    return "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
}

/** The four corners of the picture as a person should see it: 64 wide, 32 high. */
const REENCODER_UPRIGHT = ['width' => 64, 'height' => 32, 'top_left' => [255, 0, 0], 'top_right' => [0, 255, 0], 'bottom_left' => [0, 0, 255], 'bottom_right' => [255, 255, 255]];

/** @return array{0: int, 1: int, 2: int} the colour the upright picture has at (x, y) */
function reencoderUprightColour(int $x, int $y): array
{
    $left = $x < REENCODER_UPRIGHT['width'] / 2;
    $top = $y < REENCODER_UPRIGHT['height'] / 2;

    return match (true) {
        $top && $left => REENCODER_UPRIGHT['top_left'],
        $top => REENCODER_UPRIGHT['top_right'],
        $left => REENCODER_UPRIGHT['bottom_left'],
        default => REENCODER_UPRIGHT['bottom_right'],
    };
}

/**
 * The JPEG a camera held in EXIF orientation $orientation would store for the upright picture, with the EXIF block.
 * Built pixel by pixel from the EXIF definition (where row 0 and column 0 of the stored picture are seen), never
 * with GD's own rotate or flip, so the test does not check the code with itself:
 * 1 top/left, 2 top/right, 3 bottom/right, 4 bottom/left, 5 left/top, 6 right/top, 7 right/bottom, 8 left/bottom.
 */
function reencoderCameraJpeg(int $orientation, string $description = 'SECRET-PLACE-23.8103N-90.4125E'): string
{
    $width = REENCODER_UPRIGHT['width'];
    $height = REENCODER_UPRIGHT['height'];
    $turned = $orientation >= 5;
    $stored = imagecreatetruecolor($turned ? $height : $width, $turned ? $width : $height);
    for ($row = 0; $row < imagesy($stored); $row++) {
        for ($column = 0; $column < imagesx($stored); $column++) {
            [$x, $y] = match ($orientation) {
                1 => [$column, $row],
                2 => [$width - 1 - $column, $row],
                3 => [$width - 1 - $column, $height - 1 - $row],
                4 => [$column, $height - 1 - $row],
                5 => [$row, $column],
                6 => [$width - 1 - $row, $column],
                7 => [$width - 1 - $row, $height - 1 - $column],
                8 => [$row, $height - 1 - $column],
            };
            [$red, $green, $blue] = reencoderUprightColour($x, $y);
            imagesetpixel($stored, $column, $row, ($red << 16) | ($green << 8) | $blue);
        }
    }
    ob_start();
    imagejpeg($stored, null, 100);
    $jpeg = (string) ob_get_clean();

    return substr($jpeg, 0, 2).reencoderExifSegment($orientation, $description).substr($jpeg, 2);
}

/** @return array{red: int, green: int, blue: int, alpha: int} one pixel of an image file (alpha 0 = solid, 127 = clear) */
function reencoderPixel(string $bytes, int $x, int $y): array
{
    $image = imagecreatefromstring($bytes);
    if ($image === false) {
        throw new RuntimeException('reencoderPixel: not an image');
    }
    imagepalettetotruecolor($image);

    return imagecolorsforindex($image, (int) imagecolorat($image, $x, $y));
}

/** @param array{0: int, 1: int, 2: int} $colour */
function reencoderNear(array $pixel, array $colour): bool
{
    return abs($pixel['red'] - $colour[0]) <= 40 && abs($pixel['green'] - $colour[1]) <= 40 && abs($pixel['blue'] - $colour[2]) <= 40;
}

function reencoderRefusal(string $bytes, ImageLimits $limits): string
{
    try {
        (new ImageReencoder)->reencode($bytes, $limits);
    } catch (FileRefused $refused) {
        return $refused->reason;
    }

    return 'accepted';
}

it('has what it needs in the server image: GD with JPEG and PNG, and the exif extension', function (): void {
    foreach (['imagecreatefrompng', 'imagecreatefromjpeg', 'imagepng', 'imagejpeg', 'getimagesizefromstring', 'exif_read_data'] as $function) {
        expect(function_exists($function))->toBeTrue("{$function}() is missing");
    }

    expect(extension_loaded('gd'))->toBeTrue()
        ->and(extension_loaded('exif'))->toBeTrue()
        ->and(gd_info()['JPEG Support'] ?? false)->toBeTrue()
        ->and(gd_info()['PNG Support'] ?? false)->toBeTrue();
});

it('writes a PNG again from its pixels: same picture, only the chunks a picture needs', function (): void {
    $png = reencoderPng(40, 30, function (GdImage $image): void {
        imagefilledrectangle($image, 0, 0, 19, 29, imagecolorallocatealpha($image, 200, 10, 10, 0));
    });

    $out = (new ImageReencoder)->reencode($png, new ImageLimits);

    expect($out)->toBeInstanceOf(ReencodedImage::class)
        ->and($out->mime)->toBe('image/png')
        ->and([$out->width, $out->height])->toBe([40, 30])
        ->and(reencoderPngChunks($out->bytes))->toBe(['IHDR', 'IDAT', 'IEND'])
        ->and(reencoderPixel($out->bytes, 5, 5))->toBe(['red' => 200, 'green' => 10, 'blue' => 10, 'alpha' => 0])
        ->and(reencoderPixel($out->bytes, 30, 5))->toBe(['red' => 10, 'green' => 20, 'blue' => 30, 'alpha' => 0]);
});

it('drops text chunks and everything after the end of the image (a polyglot tail is gone)', function (): void {
    $clean = reencoderPng(16, 16);
    $iend = strrpos($clean, 'IEND') - 4;
    $dirty = substr($clean, 0, $iend)
        .reencoderPngChunk('tEXt', "Comment\0HIDDEN-NOTE-IN-TEXT-CHUNK")
        .reencoderPngChunk('eXIf', "MM\x00\x2A".'HIDDEN-EXIF-IN-PNG')
        .substr($clean, $iend)
        .'<?php echo "HIDDEN-SCRIPT-TAIL"; ?>'."PK\x03\x04".'%PDF-1.7 HIDDEN-PDF-TAIL';

    expect(reencoderPngChunks($dirty))->toContain('tEXt', 'eXIf', 'TAIL');

    $out = (new ImageReencoder)->reencode($dirty, new ImageLimits)->bytes;

    expect(reencoderPngChunks($out))->toBe(['IHDR', 'IDAT', 'IEND'])
        ->and($out)->not->toContain('HIDDEN')
        ->and($out)->not->toContain('<?php')
        ->and($out)->not->toContain('%PDF-')
        ->and(substr($out, -12))->toBe(reencoderPngChunk('IEND', ''));
});

it('keeps the transparency of a PNG, pixel for pixel', function (): void {
    $png = reencoderPng(3, 1, function (GdImage $image): void {
        imagesetpixel($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagesetpixel($image, 1, 0, imagecolorallocatealpha($image, 255, 0, 0, 64));
        imagesetpixel($image, 2, 0, imagecolorallocatealpha($image, 0, 0, 255, 0));
    });

    $out = (new ImageReencoder)->reencode($png, new ImageLimits)->bytes;

    expect(reencoderPixel($out, 0, 0)['alpha'])->toBe(127)
        ->and(reencoderPixel($out, 1, 0))->toBe(['red' => 255, 'green' => 0, 'blue' => 0, 'alpha' => 64])
        ->and(reencoderPixel($out, 2, 0))->toBe(['red' => 0, 'green' => 0, 'blue' => 255, 'alpha' => 0]);
});

it('keeps the see-through colour of a palette PNG', function (): void {
    $image = imagecreate(4, 4);
    $clear = imagecolorallocate($image, 0, 255, 0);
    $solid = imagecolorallocate($image, 120, 60, 30);
    imagefill($image, 0, 0, $clear);
    imagesetpixel($image, 3, 3, $solid);
    imagecolortransparent($image, $clear);
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();

    $out = (new ImageReencoder)->reencode($png, new ImageLimits)->bytes;

    expect(reencoderPixel($out, 0, 0)['alpha'])->toBe(127)
        ->and(reencoderPixel($out, 3, 3))->toBe(['red' => 120, 'green' => 60, 'blue' => 30, 'alpha' => 0]);
});

it('turns a phone photo upright before the EXIF block goes, for every orientation', function (int $orientation): void {
    $jpeg = reencoderCameraJpeg($orientation);
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $jpeg);
    rewind($stream);
    // The test picture really is what it claims: a JPEG whose EXIF block names this orientation.
    expect(exif_read_data($stream)['Orientation'] ?? null)->toBe($orientation)
        ->and($jpeg)->toContain('SECRET-PLACE');

    $out = (new ImageReencoder)->reencode($jpeg, new ImageLimits);

    expect($out->mime)->toBe('image/jpeg')
        ->and([$out->width, $out->height])->toBe([REENCODER_UPRIGHT['width'], REENCODER_UPRIGHT['height']])
        ->and(reencoderNear(reencoderPixel($out->bytes, 8, 4), REENCODER_UPRIGHT['top_left']))->toBeTrue('top left')
        ->and(reencoderNear(reencoderPixel($out->bytes, 56, 4), REENCODER_UPRIGHT['top_right']))->toBeTrue('top right')
        ->and(reencoderNear(reencoderPixel($out->bytes, 8, 28), REENCODER_UPRIGHT['bottom_left']))->toBeTrue('bottom left')
        ->and(reencoderNear(reencoderPixel($out->bytes, 56, 28), REENCODER_UPRIGHT['bottom_right']))->toBeTrue('bottom right')
        // No EXIF (e1), no other application block but JFIF (e0), no comment (fe): pixels and coding tables only.
        ->and(array_values(array_diff(reencoderJpegMarkers($out->bytes), ['e0', 'db', 'c0', 'c2', 'c4', 'dd', 'da'])))->toBe([])
        ->and($out->bytes)->not->toContain('Exif')
        ->and($out->bytes)->not->toContain('SECRET-PLACE')
        ->and(substr($out->bytes, -2))->toBe("\xFF\xD9");
})->with([1, 2, 3, 4, 5, 6, 7, 8]);

it('drops bytes hidden after the end of a JPEG', function (): void {
    $jpeg = reencoderCameraJpeg(1).'<?php echo "HIDDEN-SCRIPT-TAIL"; ?>';

    $out = (new ImageReencoder)->reencode($jpeg, new ImageLimits)->bytes;

    expect($out)->not->toContain('HIDDEN')
        ->and(substr($out, -2))->toBe("\xFF\xD9");
});

it('refuses a file that declares 30000 x 30000 before a pixel is allocated', function (bool $downscale): void {
    $bomb = reencoderHeaderOnlyPng(30000, 30000);
    expect(strlen($bomb))->toBeLessThan(200);
    $before = memory_get_peak_usage(true);

    // A decoder that ran first would answer "unreadable" (the pixel data is not there) or die for want of
    // 3.6 GB; "too large" can only come from the header.
    expect(reencoderRefusal($bomb, new ImageLimits(downscale: $downscale)))->toBe('image_too_large')
        ->and(memory_get_peak_usage(true) - $before)->toBeLessThan(4 * 1024 * 1024);
})->with(['the caller refuses large images' => false, 'the caller allows a downscale' => true]);

it('checks the caller\'s limits on the header numbers, before decoding', function (int $width, int $height, string $reason): void {
    // A logo (plan-WP-09 decision 25): PNG only, 128 to 2048 px each side, never scaled.
    $logo = new ImageLimits(types: ['image/png'], minSide: 128, maxSide: 2048, downscale: false);

    // Header-only files again: a size outside the limits is refused as such, never as "unreadable".
    expect(reencoderRefusal(reencoderHeaderOnlyPng($width, $height), $logo))->toBe($reason);
})->with([
    'too narrow' => [127, 500, 'image_too_small'],
    'too low' => [500, 127, 'image_too_small'],
    'too wide' => [2049, 500, 'image_too_large'],
    'too high' => [500, 2049, 'image_too_large'],
    'inside the limits, so the decoder is asked and finds no pixels' => [2048, 128, 'image_unreadable'],
]);

it('accepts only the types the caller lists, found from the bytes', function (): void {
    $pngOnly = new ImageLimits(types: ['image/png']);

    expect(reencoderRefusal(reencoderCameraJpeg(1), $pngOnly))->toBe('type')
        ->and(reencoderRefusal('%PDF-1.7 not an image', new ImageLimits))->toBe('type')
        ->and(reencoderRefusal('GIF89a'.str_repeat("\0", 40), new ImageLimits))->toBe('type')
        ->and(reencoderRefusal('', new ImageLimits))->toBe('type')
        ->and(reencoderRefusal(reencoderPng(8, 8), $pngOnly))->toBe('accepted');
});

it('refuses a broken image as unreadable, without a warning or another error', function (): void {
    $png = reencoderPng(32, 32);
    $broken = substr($png, 0, 60).str_repeat('x', 40);
    $jpeg = reencoderCameraJpeg(1);

    expect(reencoderRefusal($broken, new ImageLimits))->toBe('image_unreadable')
        ->and(reencoderRefusal(substr($jpeg, 0, 2)."\xFF\xD9", new ImageLimits))->toBe('image_unreadable');
});

it('scales an image above the cap down when the caller allows it, and refuses it when not', function (): void {
    $wide = reencoderPng(400, 100, function (GdImage $image): void {
        imagefilledrectangle($image, 0, 0, 199, 99, imagecolorallocatealpha($image, 250, 250, 0, 0));
    });

    $out = (new ImageReencoder)->reencode($wide, new ImageLimits(maxSide: 200, downscale: true));

    expect([$out->width, $out->height])->toBe([200, 50])
        ->and(getimagesizefromstring($out->bytes))->toMatchArray([0 => 200, 1 => 50])
        ->and(reencoderNear(reencoderPixel($out->bytes, 20, 25), [250, 250, 0]))->toBeTrue()
        ->and(reencoderNear(reencoderPixel($out->bytes, 180, 25), [10, 20, 30]))->toBeTrue()
        ->and(reencoderRefusal($wide, new ImageLimits(maxSide: 200, downscale: false)))->toBe('image_too_large');
});

it('never lets the long side pass 4096, the cap of the kit', function (): void {
    expect(ImageReencoder::MAX_SIDE)->toBe(4096)
        ->and((new ImageLimits)->maxSide)->toBe(4096);

    $panorama = reencoderPng(4100, 10);
    $out = (new ImageReencoder)->reencode($panorama, new ImageLimits(downscale: true));

    expect([$out->width, $out->height])->toBe([4096, 10])
        ->and(reencoderRefusal($panorama, new ImageLimits))->toBe('image_too_large')
        ->and(fn () => new ImageLimits(maxSide: 4097))->toThrow(InvalidArgumentException::class);
});

it('keeps a thin image at least one pixel high after a downscale', function (): void {
    $out = (new ImageReencoder)->reencode(reencoderPng(300, 1), new ImageLimits(maxSide: 100, downscale: true));

    expect([$out->width, $out->height])->toBe([100, 1]);
});

it('refuses, before decoding, an image the memory left cannot hold', function (): void {
    // 4000 x 3000 declared, no pixel data: with memory to spare the decoder is asked (and finds nothing) ...
    $photo = reencoderHeaderOnlyPng(4000, 3000);
    expect(reencoderRefusal($photo, new ImageLimits))->toBe('image_unreadable');

    // ... with 16 MB left it is refused from the header alone, instead of the request dying half way.
    $limit = ini_get('memory_limit');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 16 * 1024 * 1024));
    try {
        expect(reencoderRefusal($photo, new ImageLimits))->toBe('image_too_large');
    } finally {
        ini_set('memory_limit', (string) $limit);
    }
});

it('refuses limits that make no sense', function (Closure $make): void {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'no type' => [fn () => new ImageLimits(types: [])],
    'a type the re-encoder cannot write' => [fn () => new ImageLimits(types: ['image/gif'])],
    'a minimum below one pixel' => [fn () => new ImageLimits(minSide: 0)],
    'a minimum above the maximum' => [fn () => new ImageLimits(minSide: 300, maxSide: 200)],
]);
