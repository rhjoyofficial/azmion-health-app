<?php

declare(strict_types=1);

use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\ImageVariant;
use App\Core\Files\ImageVariants;
use App\Core\Files\ReencodedImage;

/*
 * ImageVariants (shared base of WP-10 and WP-11, plan-WP-10 "Shared base" item 4 and decision 31): small WebP copies
 * of a picture ImageReencoder wrote. make($image, $widths, $maxBytes) returns one copy per asked width that is not
 * wider than the original, at quality 80, stepping to 60 and 40 to meet $maxBytes, and leaves a width out when it
 * still cannot. It stores nothing, holds no width list of its own, and applies the "fits in memory" rule before it
 * decodes: a copy that does not fit is left out, never a fatal error.
 *
 * WebP only, with no JPEG fallback: the first test fails loudly, by name, where this PHP has no WebP.
 *
 * Every image here is made in the test, so no binary file sits in the repo.
 */

/** A JPEG photo as ImageReencoder hands it on: a colour gradient, so it scales and compresses like a photo. */
function variantsPhoto(int $width, int $height): ReencodedImage
{
    $image = imagecreatetruecolor($width, $height);
    for ($x = 0; $x < $width; $x++) {
        imageline($image, $x, 0, $x, $height - 1, (int) imagecolorallocate($image, intdiv(255 * $x, $width), 120, 255 - intdiv(255 * $x, $width)));
    }
    ob_start();
    imagejpeg($image, null, 90);

    return (new ImageReencoder)->reencode((string) ob_get_clean(), new ImageLimits);
}

/** A picture of noise (the densest picture there is: its copies are large at every quality), as JPEG or PNG. */
function variantsNoise(int $width, int $height, string $mime = 'image/jpeg'): ReencodedImage
{
    $tile = imagecreatetruecolor(128, 128);
    for ($y = 0; $y < 128; $y++) {
        for ($x = 0; $x < 128; $x++) {
            imagesetpixel($tile, $x, $y, random_int(0, 0xFFFFFF));
        }
    }
    $image = imagecreatetruecolor($width, $height);
    imagesettile($image, $tile);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, IMG_COLOR_TILED);
    ob_start();
    $mime === 'image/png' ? imagepng($image) : imagejpeg($image, null, 100);

    return (new ImageReencoder)->reencode((string) ob_get_clean(), new ImageLimits);
}

/** A PNG whose left half is fully clear and whose right half is solid red. */
function variantsHalfClearPng(int $width, int $height): ReencodedImage
{
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, $height - 1, (int) imagecolorallocatealpha($image, 220, 20, 20, 0));
    ob_start();
    imagepng($image);

    return (new ImageReencoder)->reencode((string) ob_get_clean(), new ImageLimits);
}

function variantsPngChunk(string $type, string $data = ''): string
{
    return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
}

/** A real PNG of zeros (fully clear), made by hand so that a very large one costs the test almost nothing. */
function variantsBlankPng(int $width, int $height): string
{
    $rows = str_repeat("\0", $height * (1 + 4 * $width));

    return "\x89PNG\r\n\x1A\n".variantsPngChunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
        .variantsPngChunk('IDAT', (string) gzcompress($rows, 1)).variantsPngChunk('IEND');
}

/**
 * What a copy's bytes really are, read back from the bytes alone.
 *
 * @return array{mime: string, width: int, height: int, riff: bool}
 */
function variantsRead(string $bytes): array
{
    $info = getimagesizefromstring($bytes);

    return [
        'mime' => is_array($info) ? (string) $info['mime'] : 'unreadable',
        'width' => is_array($info) ? (int) $info[0] : 0,
        'height' => is_array($info) ? (int) $info[1] : 0,
        'riff' => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP',
    ];
}

/** @return array{red: int, green: int, blue: int, alpha: int} one pixel of a WebP copy, decoded again */
function variantsPixel(string $webp, int $x, int $y): array
{
    $image = imagecreatefromstring($webp);
    if ($image === false) {
        throw new RuntimeException('the copy cannot be decoded');
    }
    imagealphablending($image, false);

    return imagecolorsforindex($image, (int) imagecolorat($image, $x, $y));
}

/**
 * How making copies of $bytes ends under each memory_limit (in MB), each in a process of its own: `copies:<widths>`,
 * `not started` (the limit was too low to even hold the file: not the class's doing), or `DIED ...` with the error.
 *
 * @param  list<int>  $widths
 * @param  list<int>  $limits
 * @return array<string, string>
 */
function variantsOutcomes(string $bytes, array $widths, array $limits): array
{
    $file = (string) tempnam(sys_get_temp_dir(), 'variants');
    file_put_contents($file, $bytes);
    $script = dirname(__DIR__, 3).'/Fixtures/Files/variants-under-limit.php';
    $outcomes = [];
    try {
        foreach ($limits as $limit) {
            $process = proc_open(
                [PHP_BINARY, '-d', "memory_limit={$limit}M", '-d', 'display_errors=stderr', $script, $file, implode(',', $widths)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            $out = explode("\n", trim((string) stream_get_contents($pipes[1])));
            $error = trim((string) stream_get_contents($pipes[2]));
            $code = is_resource($process) ? proc_close($process) : -1;
            $outcomes["{$limit}M"] = match (true) {
                ! str_starts_with($out[0], 'READY') => 'not started',
                $code === 0 && count($out) === 2 => (string) preg_replace('/ .*/', '', $out[1]),
                default => 'DIED '.substr((string) preg_replace('/\s+/', ' ', $error), 0, 200),
            };
        }
    } finally {
        @unlink($file);
    }

    return $outcomes;
}

it('HAS WEBP IN THIS PHP: imagewebp() exists and GD reports WebP support (no JPEG fallback: without WebP this must be red)', function (): void {
    $gd = function_exists('gd_info') ? gd_info() : [];

    expect(function_exists('imagewebp'))->toBeTrue('NO WEBP: this PHP has no imagewebp(). ImageVariants makes WebP only. Stop and report to the lead (plan-WP-10, Shared base item 4).')
        ->and($gd['WebP Support'] ?? false)->toBeTrue('NO WEBP: GD is built without WebP support. ImageVariants makes WebP only. Stop and report to the lead (plan-WP-10, Shared base item 4).')
        ->and(function_exists('imagecreatefromwebp'))->toBeTrue('NO WEBP: this PHP cannot read a WebP file back.');

    // And it really writes one: four pixels through GD itself, read back as WebP.
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    $written = imagewebp($image, null, 80);
    $bytes = (string) ob_get_clean();

    expect($written)->toBeTrue('NO WEBP: imagewebp() wrote nothing.')
        ->and(variantsRead($bytes))->toBe(['mime' => 'image/webp', 'width' => 2, 'height' => 2, 'riff' => true]);
});

it('makes one WebP copy per asked width, and none wider than the original', function (): void {
    $copies = (new ImageVariants)->make(variantsPhoto(1200, 800), [480, 960, 1600]);

    expect($copies)->toHaveCount(2)
        ->and($copies)->each->toBeInstanceOf(ImageVariant::class)
        ->and([$copies[0]->width, $copies[0]->height])->toBe([480, 320])
        ->and([$copies[1]->width, $copies[1]->height])->toBe([960, 640])
        ->and(variantsRead($copies[0]->bytes))->toBe(['mime' => 'image/webp', 'width' => 480, 'height' => 320, 'riff' => true])
        ->and(variantsRead($copies[1]->bytes))->toBe(['mime' => 'image/webp', 'width' => 960, 'height' => 640, 'riff' => true])
        ->and(ImageVariants::MIME)->toBe('image/webp');
});

it('writes every copy at quality 80 when no size is asked for', function (): void {
    $copies = (new ImageVariants)->make(variantsPhoto(1200, 800), [480, 960]);

    expect(array_map(fn (ImageVariant $copy): int => $copy->quality, $copies))->toBe([80, 80]);
});

it('makes a copy at the width of the original itself, and leaves out a width one pixel wider', function (): void {
    $copies = (new ImageVariants)->make(variantsPhoto(960, 540), [960, 961]);

    expect($copies)->toHaveCount(1)
        ->and(variantsRead($copies[0]->bytes))->toBe(['mime' => 'image/webp', 'width' => 960, 'height' => 540, 'riff' => true]);
});

it('gives nothing when every asked width is wider than the original, or when no width is asked', function (): void {
    $small = variantsPhoto(300, 200);

    expect((new ImageVariants)->make($small, [480, 960]))->toBe([])
        ->and((new ImageVariants)->make($small, []))->toBe([]);
});

it('keeps the shape of the picture: the height is rounded to the nearest pixel and is never 0', function (int $width, int $height, int $asked, int $expected): void {
    $copies = (new ImageVariants)->make(variantsPhoto($width, $height), [$asked]);

    expect($copies)->toHaveCount(1)
        ->and([$copies[0]->width, $copies[0]->height])->toBe([$asked, $expected])
        ->and(variantsRead($copies[0]->bytes)['height'])->toBe($expected);
})->with([
    'a portrait photo' => [900, 1600, 480, 853],          // 853.33
    'rounded up' => [1001, 667, 480, 320],                // 319.84
    'a strip that would round to 0' => [1000, 3, 100, 1], // 0.3
]);

it('returns the copies smallest first and one per width, whatever order and however often a width is asked', function (): void {
    $copies = (new ImageVariants)->make(variantsPhoto(1200, 800), [960, 480, 960, 480]);

    expect(array_map(fn (ImageVariant $copy): int => $copy->width, $copies))->toBe([480, 960]);
});

it('steps the quality from 80 to 60 to 40 to meet the size asked for, and leaves the width out when 40 is still too large', function (): void {
    $noise = variantsNoise(640, 480);
    $variants = new ImageVariants;

    $at80 = $variants->make($noise, [400])[0];
    $at60 = $variants->make($noise, [400], strlen($at80->bytes) - 1);
    $at40 = $variants->make($noise, [400], strlen($at60[0]->bytes) - 1);

    expect($at80->quality)->toBe(80)
        ->and($at60)->toHaveCount(1)
        ->and($at60[0]->quality)->toBe(60)
        ->and(strlen($at60[0]->bytes))->toBeLessThan(strlen($at80->bytes))
        ->and($at40)->toHaveCount(1)
        ->and($at40[0]->quality)->toBe(40)
        ->and(strlen($at40[0]->bytes))->toBeLessThan(strlen($at60[0]->bytes))
        ->and(variantsRead($at40[0]->bytes))->toBe(['mime' => 'image/webp', 'width' => 400, 'height' => 300, 'riff' => true])
        // Exactly the size asked for is enough: quality 80 stays.
        ->and($variants->make($noise, [400], strlen($at80->bytes))[0]->quality)->toBe(80)
        // One byte less than the smallest it can do: no copy of this width, and no error.
        ->and($variants->make($noise, [400], strlen($at40[0]->bytes) - 1))->toBe([]);
});

it('leaves out only the width that cannot meet the size: the others are still made', function (): void {
    $noise = variantsNoise(640, 480);
    $variants = new ImageVariants;
    $small = $variants->make($noise, [160])[0];

    // The 160 px copy fits at quality 80; a 640 px copy of noise is far larger than that at every quality.
    $copies = $variants->make($noise, [160, 640], strlen($small->bytes));

    expect(array_map(fn (ImageVariant $copy): array => [$copy->width, $copy->quality], $copies))->toBe([[160, 80]]);
});

it('keeps the transparency of a PNG in its copy', function (): void {
    $copies = (new ImageVariants)->make(variantsHalfClearPng(400, 200), [200]);

    expect($copies)->toHaveCount(1)
        ->and(variantsRead($copies[0]->bytes))->toBe(['mime' => 'image/webp', 'width' => 200, 'height' => 100, 'riff' => true]);
    $clear = variantsPixel($copies[0]->bytes, 20, 50);
    $red = variantsPixel($copies[0]->bytes, 180, 50);
    expect($clear['alpha'])->toBe(127)
        ->and($red['alpha'])->toBe(0)
        ->and($red['red'])->toBeGreaterThan(190)
        ->and($red['green'])->toBeLessThan(60)
        ->and($red['blue'])->toBeLessThan(60);
});

it('keeps the colours of a photo in its copy', function (): void {
    // The gradient runs from blue (left) to red (right) with green held at 120.
    $copy = (new ImageVariants)->make(variantsPhoto(1200, 800), [480])[0];
    $left = variantsPixel($copy->bytes, 10, 160);
    $right = variantsPixel($copy->bytes, 470, 160);

    expect($left['blue'])->toBeGreaterThan(200)
        ->and($left['red'])->toBeLessThan(50)
        ->and($right['red'])->toBeGreaterThan(200)
        ->and($right['blue'])->toBeLessThan(50)
        ->and(abs($left['green'] - 120))->toBeLessThan(25);
});

it('refuses what only a mistake in the caller can send', function (Closure $call, string $message): void {
    expect($call)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a width of 0' => [fn () => (new ImageVariants)->make(variantsPhoto(300, 200), [0]), 'width'],
    'a negative width' => [fn () => (new ImageVariants)->make(variantsPhoto(300, 200), [-480]), 'width'],
    'a size of 0 bytes' => [fn () => (new ImageVariants)->make(variantsPhoto(300, 200), [160], 0), 'maxBytes'],
    'a type ImageReencoder never writes' => [fn () => (new ImageVariants)->make(new ReencodedImage('GIF89a', 'image/gif', 10, 10), [5]), 'image/gif'],
    'bytes that are not the picture the object says' => [
        function (): void {
            $photo = variantsPhoto(300, 200);
            (new ImageVariants)->make(new ReencodedImage($photo->bytes, $photo->mime, 3000, 2000), [160]);
        },
        'size',
    ],
    'a PNG that says it is a JPEG' => [
        function (): void {
            $png = variantsHalfClearPng(300, 200);
            (new ImageVariants)->make(new ReencodedImage($png->bytes, 'image/jpeg', 300, 200), [160]);
        },
        'image/jpeg',
    ],
]);

it('needs nothing to be built and keeps no width list: the caller passes the widths every time', function (): void {
    $class = new ReflectionClass(ImageVariants::class);
    $constants = array_keys($class->getConstants());

    expect($class->getConstructor()?->getNumberOfParameters() ?? 0)->toBe(0)
        ->and($class->isFinal())->toBeTrue()
        ->and(array_values(array_filter($constants, fn (string $name): bool => str_contains($name, 'WIDTH'))))->toBe([])
        ->and(ImageVariants::QUALITIES)->toBe([80, 60, 40]);
});

it('never dies for lack of memory: under any memory_limit the answer is the copies that fit, down to none', function (): void {
    // 1536 x 1536 of noise as a PNG: a file of about 9 MB, 21 MB to decode, up to 33 MB more for the widest copy.
    $picture = variantsNoise(1536, 1536, 'image/png');
    $outcomes = variantsOutcomes($picture->bytes, [480, 960, 1536], range(16, 112, 6));

    $died = array_filter($outcomes, fn (string $outcome): bool => str_starts_with($outcome, 'DIED'));
    $answers = array_values(array_unique(array_values(array_diff($outcomes, ['not started']))));

    expect($died)->toBe([])
        // The limits tried really cross the edge: too low for any copy at one end, enough for all three at the other.
        ->and($answers)->toContain('copies:')
        ->and($answers)->toContain('copies:480,960,1536')
        ->and(array_diff($answers, ['copies:', 'copies:480', 'copies:480,960', 'copies:480,960,1536']))->toBe([]);
});

it('leaves out a copy that would pass the working budget of one picture, and still makes the one that fits', function (): void {
    // 4096 x 4096, the largest picture ImageReencoder writes: decoding it takes about 150 MB. A copy at 480 fits
    // beside it. A copy at the full 4096 would need about 230 MB more: over ImageReencoder::MAX_WORKING_BYTES.
    $largest = new ReencodedImage(variantsBlankPng(4096, 4096), 'image/png', 4096, 4096);
    memory_reset_peak_usage();
    $before = memory_get_usage();

    $copies = (new ImageVariants)->make($largest, [480, 4096]);

    expect(array_map(fn (ImageVariant $copy): int => $copy->width, $copies))->toBe([480])
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(ImageReencoder::MAX_WORKING_BYTES);
});
