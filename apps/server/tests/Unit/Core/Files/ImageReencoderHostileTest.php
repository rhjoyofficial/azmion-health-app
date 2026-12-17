<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\JpegStructure;

/*
 * ImageReencoder against files made to hurt the server (shared base, piece 2; two findings of the security review
 * of commit 4309349, and a third found while answering them). The class is the door for anonymous uploads
 * (identity evidence, WP-08) and for logos and CMS images (WP-09).
 *
 * 1. Two readers, two sizes. PHP reads the size of a JPEG from its header one way, libjpeg (inside GD) another.
 *    A file can show PHP 64 x 64 and libjpeg 6000 x 6000: the size checks pass on the small number, the decoder
 *    allocates for the large one. So the structure is read here, strictly, before the decoder sees the file.
 * 2. Memory the size check did not count. A progressive (or other multi-scan) JPEG makes libjpeg hold the whole
 *    picture's coefficients, on top of the pixels and OUTSIDE PHP's memory_limit.
 * 3. A PNG can carry compressed text chunks that libpng inflates and keeps, 8 MB each, outside PHP's memory_limit:
 *    a 0.4 MB file of 16 x 16 pixels made the process hold 467 MB. Only the chunks a picture needs reach the decoder.
 *
 * Every file here is made in the test. "No large allocation" is measured, in PHP (peak) and for the whole process
 * (the kernel's high-water mark), so a refusal that comes after the damage does not pass.
 */

function hostileSegment(int $marker, string $payload): string
{
    return "\xFF".chr($marker).pack('n', strlen($payload) + 2).$payload;
}

/** A real JPEG made by GD: a blue square, baseline or progressive. */
function hostileJpeg(int $width = 64, int $height = 64, bool $progressive = false): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, 0x3366CC);
    imageinterlace($image, $progressive);
    ob_start();
    imagejpeg($image, null, 90);

    return (string) ob_get_clean();
}

/** @return array{at: int, length: int}|null where the first segment with one of $markers starts, and its length field */
function hostileJpegFind(string $jpeg, array $markers): ?array
{
    $at = 2;
    while ($at + 4 <= strlen($jpeg) && $jpeg[$at] === "\xFF") {
        $marker = ord($jpeg[$at + 1]);
        $length = (int) unpack('n', substr($jpeg, $at + 2, 2))[1];
        if (in_array($marker, $markers, true)) {
            return ['at' => $at, 'length' => $length];
        }
        if ($marker === 0xDA) {
            return null;
        }
        $at += 2 + $length;
    }

    return null;
}

/** The same file with another size written in its frame header (what the decoder will believe). */
function hostileJpegSized(string $jpeg, int $width, int $height): string
{
    $frame = hostileJpegFind($jpeg, [0xC0, 0xC1, 0xC2]) ?? throw new RuntimeException('no frame header');

    return substr($jpeg, 0, $frame['at'] + 5).pack('nn', $height, $width).substr($jpeg, $frame['at'] + 9);
}

/** The same file with $bytes put in front of its first segment of $marker. */
function hostileJpegInsert(string $jpeg, int $marker, string $bytes): string
{
    $segment = hostileJpegFind($jpeg, [$marker]) ?? throw new RuntimeException('no such segment');

    return substr($jpeg, 0, $segment['at']).$bytes.substr($jpeg, $segment['at']);
}

/** The same file with its first segment of $marker replaced by $bytes. */
function hostileJpegReplace(string $jpeg, int $marker, string $bytes): string
{
    $segment = hostileJpegFind($jpeg, [$marker]) ?? throw new RuntimeException('no such segment');

    return substr($jpeg, 0, $segment['at']).$bytes.substr($jpeg, $segment['at'] + 2 + $segment['length']);
}

/** A frame header (SOF) segment: 8 bit unless said, components as [h, v] sampling pairs. */
function hostileFrame(int $marker, int $width, int $height, array $sampling = [[2, 2], [1, 1], [1, 1]], int $precision = 8): string
{
    $components = '';
    foreach ($sampling as $index => [$h, $v]) {
        $components .= chr($index + 1).chr(($h << 4) | $v).chr($index === 0 ? 0 : 1);
    }

    return hostileSegment($marker, chr($precision).pack('nn', $height, $width).chr(count($sampling)).$components);
}

/**
 * Finding 1. A JPEG that shows two sizes: 64 x 64 to PHP's getimagesize, 6000 x 6000 to libjpeg.
 * The marker after the start ($parameterless: TEM or a restart marker) has no length. libjpeg knows that and reads
 * on, to the real frame header. PHP takes the next two bytes (FF FE, the start of a comment) for a length and
 * jumps 65534 bytes ahead, into a second comment, where a small frame header is waiting for it.
 */
function hostileJpegTwoSizes(int $parameterless): string
{
    $large = hostileJpegSized(hostileJpeg(), 6000, 6000);
    $first = hostileSegment(0xFE, str_repeat('A', 59998));
    $second = hostileSegment(0xFE, str_repeat('B', 65534 - strlen($first) - 4).hostileFrame(0xC0, 64, 64).'CCCCCCCC');

    return "\xFF\xD8\xFF".chr($parameterless).$first.$second.substr($large, 2);
}

function hostilePngChunk(string $type, string $data, ?int $crc = null): string
{
    return pack('N', strlen($data)).$type.$data.pack('N', $crc ?? crc32($type.$data));
}

function hostileIhdr(int $width, int $height, int $depth = 8, int $colour = 6, int $interlace = 0): string
{
    return hostilePngChunk('IHDR', pack('NNCCCCC', $width, $height, $depth, $colour, 0, 0, $interlace));
}

/** A real PNG made by GD. */
function hostilePng(int $width = 16, int $height = 16, bool $interlaced = false, bool $palette = false): string
{
    // A palette picture gets its two colours as palette entries; a true-colour one as plain numbers.
    $image = $palette ? imagecreate($width, $height) : imagecreatetruecolor($width, $height);
    $blue = $palette ? (int) imagecolorallocate($image, 0x33, 0x66, 0xCC) : 0x3366CC;
    $red = $palette ? (int) imagecolorallocate($image, 0xCC, 0x33, 0x00) : 0xCC3300;
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $blue);
    imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, intdiv($height, 2) - 1, $red);
    imageinterlace($image, $interlaced);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/** @return list<array{type: string, data: string}> the chunks of a PNG, in file order */
function hostilePngChunks(string $png): array
{
    $chunks = [];
    $at = 8;
    while ($at + 12 <= strlen($png)) {
        $length = (int) unpack('N', substr($png, $at, 4))[1];
        $chunks[] = ['type' => substr($png, $at + 4, 4), 'data' => substr($png, $at + 8, $length)];
        $at += 12 + $length;
    }

    return $chunks;
}

/** A PNG from a list of chunks: ['IHDR' => data] pairs as [type, data], or ready bytes. */
function hostilePngFrom(array $chunks): string
{
    $png = "\x89PNG\r\n\x1A\n";
    foreach ($chunks as $chunk) {
        $png .= is_string($chunk) ? $chunk : hostilePngChunk($chunk[0], $chunk[1]);
    }

    return $png;
}

/** A real PNG with $extra (ready chunk bytes) put in front of the first chunk of $before. */
function hostilePngWith(string $extra, string $before = 'IDAT', ?string $png = null): string
{
    $png ??= hostilePng();
    $at = strpos($png, $before) - 4;

    return substr($png, 0, $at).$extra.substr($png, $at);
}

/**
 * What $work costs: the peak inside PHP's memory_limit, and the high-water mark of the whole process (which also
 * counts what libjpeg and libpng take for themselves). MB. `process` is null where the kernel does not tell (not Linux).
 *
 * @return array{php: float, process: float|null, result: mixed}
 */
function hostileCost(Closure $work): array
{
    $status = fn (string $key): ?float => is_readable('/proc/self/status') && preg_match('/'.$key.':\s+(\d+) kB/', (string) file_get_contents('/proc/self/status'), $match) === 1
        ? (int) $match[1] / 1024
        : null;
    gc_collect_cycles();
    // "5" resets the process's peak (VmHWM) to what it holds now; refused quietly where that is not allowed.
    $reset = @file_put_contents('/proc/self/clear_refs', '5') !== false;
    $before = $status('VmRSS');
    memory_reset_peak_usage();
    $php = memory_get_usage();

    $result = $work();

    $after = $status('VmHWM');

    return [
        'php' => (memory_get_peak_usage() - $php) / 1048576,
        'process' => $reset && $before !== null && $after !== null ? $after - $before : null,
        'result' => $result,
    ];
}

function hostileRefusal(string $bytes, ?ImageLimits $limits = null): string
{
    try {
        (new ImageReencoder)->reencode($bytes, $limits ?? new ImageLimits(downscale: true));
    } catch (FileRefused $refused) {
        return $refused->reason;
    }

    return 'accepted';
}

/** The refusal of $bytes, and proof that refusing cost next to nothing: under 8 MB, in PHP and in the whole process. */
function hostileCheapRefusal(string $bytes, ?ImageLimits $limits = null): string
{
    $cost = hostileCost(fn (): string => hostileRefusal($bytes, $limits));

    expect($cost['php'])->toBeLessThan(8.0);
    if ($cost['process'] !== null) {
        expect($cost['process'])->toBeLessThan(8.0);
    }

    return $cost['result'];
}

// ---------------------------------------------------------------------------------------------------------------
// 1. Two readers, two sizes (JPEG)
// ---------------------------------------------------------------------------------------------------------------

it('refuses a JPEG that shows PHP a small size and the decoder a large one, before the large one is allocated', function (int $marker): void {
    // 6000 x 6000 would be 144 MB of pixels; with 30000 x 30000 in the same place the request would die.
    expect(hostileCheapRefusal(hostileJpegTwoSizes($marker)))->toBe('image_unreadable');
})->with(['TEM (FF 01)' => 0x01, 'RST0 (FF D0)' => 0xD0, 'RST7 (FF D7)' => 0xD7]);

it('refuses a JPEG with two frame headers, small then large', function (): void {
    $jpeg = hostileJpegSized(hostileJpeg(), 6000, 6000);
    $two = hostileJpegInsert($jpeg, 0xC0, hostileFrame(0xC0, 64, 64));

    expect(hostileCheapRefusal($two))->toBe('image_unreadable')
        // And the other way round: the size that counts is never the second one.
        ->and(hostileCheapRefusal(hostileJpegInsert(hostileJpeg(), 0xDA, hostileFrame(0xC0, 6000, 6000))))->toBe('image_unreadable');
});

it('refuses a JPEG whose segments do not follow each other exactly', function (string $between): void {
    // A gap is where two readers start to disagree: one skips it, the other stops or reads it as a length.
    expect(hostileCheapRefusal(hostileJpegInsert(hostileJpeg(), 0xC0, $between)))->toBe('image_unreadable');
})->with([
    'bytes between two segments' => ['GARBAGE'],
    'fill bytes between two segments' => ["\xFF\xFF\xFF"],
    'a zero byte' => ["\x00"],
]);

it('refuses every marker before the scan that a photo does not need', function (string $segment): void {
    expect(hostileCheapRefusal(hostileJpegInsert(hostileJpeg(), 0xC0, $segment)))->toBe('image_unreadable');
})->with([
    'a second start of image' => ["\xFF\xD8"],
    'an end of image' => ["\xFF\xD9"],
    'DNL, the line count given later' => [hostileSegment(0xDC, pack('n', 6000))],
    'DHP, a hierarchical frame' => [hostileSegment(0xDE, 'xxxxxx')],
    'DAC, arithmetic coding' => [hostileSegment(0xCC, "\x00\x10")],
    'a reserved JPG marker' => [hostileSegment(0xF7, 'xxxx')],
]);

it('refuses a frame header the decoder would not or should not take', function (string $frame, string $reason): void {
    expect(hostileCheapRefusal(hostileJpegReplace(hostileJpeg(), 0xC0, $frame)))->toBe($reason);
})->with([
    'lossless (SOF3)' => [hostileFrame(0xC3, 64, 64), 'image_unreadable'],
    'arithmetic (SOF9)' => [hostileFrame(0xC9, 64, 64), 'image_unreadable'],
    '12 bits a sample' => [hostileFrame(0xC0, 64, 64, precision: 12), 'image_unreadable'],
    'no width' => [hostileFrame(0xC0, 0, 64), 'image_unreadable'],
    'no height (to come in a DNL)' => [hostileFrame(0xC0, 64, 0), 'image_unreadable'],
    'two components' => [hostileFrame(0xC0, 64, 64, [[1, 1], [1, 1]]), 'image_unreadable'],
    'a sampling factor of 5' => [hostileFrame(0xC0, 64, 64, [[5, 1], [1, 1], [1, 1]]), 'image_unreadable'],
    'a length that does not fit its components' => [hostileFrame(0xC0, 64, 64).'x', 'image_unreadable'],
    // Four components is CMYK, a print file. No caller needs it and it costs a third more memory: refused as a type.
    'four components (CMYK)' => [hostileFrame(0xC0, 64, 64, [[1, 1], [1, 1], [1, 1], [1, 1]]), 'type'],
]);

it('refuses a JPEG whose scan comes before its frame header, or names more components than the frame has', function (): void {
    $jpeg = hostileJpeg();
    $frame = hostileJpegFind($jpeg, [0xC0]);
    $frameBytes = substr($jpeg, $frame['at'], 2 + $frame['length']);
    $scanFirst = hostileJpegInsert(hostileJpegReplace($jpeg, 0xC0, ''), 0xDA, hostileSegment(0xDA, "\x01\x01\x00\x00\x3F\x00").$frameBytes);
    $tooMany = hostileJpegReplace($jpeg, 0xDA, hostileSegment(0xDA, "\x04\x01\x00\x02\x11\x03\x11\x04\x11\x00\x3F\x00"));
    $noScan = substr($jpeg, 0, hostileJpegFind($jpeg, [0xDA])['at']);

    expect(hostileCheapRefusal($scanFirst))->toBe('image_unreadable')
        ->and(hostileCheapRefusal($tooMany))->toBe('image_unreadable')
        ->and(hostileCheapRefusal($noScan))->toBe('image_unreadable');
});

it('still takes an ordinary camera JPEG: metadata blocks in any order, bytes after the end', function (): void {
    $jpeg = hostileJpeg(80, 40);
    $jpeg = substr($jpeg, 0, 2)
        .hostileSegment(0xE1, "Exif\0\0MM\x00\x2A\x00\x00\x00\x08\x00\x00\x00\x00\x00\x00")
        .hostileSegment(0xE2, 'MPF'.str_repeat("\0", 20))
        .hostileSegment(0xED, 'Photoshop 3.0')
        .hostileSegment(0xFE, 'a comment')
        .substr($jpeg, 2)
        .'TRAILING-SECOND-PICTURE';

    $out = (new ImageReencoder)->reencode($jpeg, new ImageLimits);

    expect([$out->width, $out->height, $out->mime])->toBe([80, 40, 'image/jpeg']);
});

// ---------------------------------------------------------------------------------------------------------------
// 2. Memory the size check did not count
// ---------------------------------------------------------------------------------------------------------------

it('states its ceilings', function (): void {
    expect(ImageReencoder::MAX_SIDE)->toBe(4096)
        // The most pixels ever decoded: a 24 megapixel camera photo (6000 x 4000) fits.
        ->and(ImageReencoder::MAX_DECODE_PIXELS)->toBe(6144 * 4096)
        // A progressive or other multi-scan JPEG: never more pixels than the largest picture this class writes.
        ->and(ImageReencoder::MAX_MULTISCAN_PIXELS)->toBe(4096 * 4096)
        // What one re-encode may plan to use in all, inside and outside PHP's limit: size the server on this.
        ->and(ImageReencoder::MAX_WORKING_BYTES)->toBe(256 * 1024 * 1024);
});

it('re-encodes a progressive JPEG like any other', function (): void {
    $progressive = hostileJpeg(64, 32, progressive: true);
    expect(hostileJpegFind($progressive, [0xC2]))->not->toBeNull();

    $out = (new ImageReencoder)->reencode($progressive, new ImageLimits);
    $pixel = imagecolorsforindex($image = imagecreatefromstring($out->bytes), (int) imagecolorat($image, 30, 15));

    expect([$out->width, $out->height])->toBe([64, 32])
        ->and(abs($pixel['red'] - 0x33) + abs($pixel['green'] - 0x66) + abs($pixel['blue'] - 0xCC))->toBeLessThan(30);
});

it('refuses, from the header, a multi-scan JPEG above its own lower ceiling', function (): void {
    // 5000 x 4000 = 20 megapixels: fine for a baseline JPEG, but as a progressive one libjpeg would hold up to
    // 120 MB of coefficients outside PHP's limit on top of the pixels.
    $progressive = hostileJpegSized(hostileJpeg(progressive: true), 5000, 4000);
    // Baseline with one component in its first scan: the decoder must also keep the whole picture's coefficients.
    $scanByScan = hostileJpegReplace(hostileJpegSized(hostileJpeg(), 5000, 4000), 0xDA, hostileSegment(0xDA, "\x01\x01\x00\x00\x3F\x00"));

    expect(hostileCheapRefusal($progressive))->toBe('image_too_large')
        ->and(hostileCheapRefusal($scanByScan))->toBe('image_too_large');
});

it('refuses, from the header, more pixels than it will ever decode, whatever the memory left', function (): void {
    // 6200 x 4100 = 25.4 megapixels. Baseline, so only the pixel ceiling stands in the way (the budget would hold).
    expect(hostileCheapRefusal(hostileJpegSized(hostileJpeg(), 6200, 4100)))->toBe('image_too_large');
});

it('refuses, from the header, a picture whose re-encode would pass the working budget, with memory to spare', function (): void {
    // A PNG of 5500 x 4500 (24.75 megapixels, under the pixel ceiling): up to 9 bytes a pixel to decode and
    // 55 MB for the new canvas is about 282 MB, over the 256 MiB one re-encode may plan for.
    $png = hostilePngFrom([hostileIhdr(5500, 4500), ['IDAT', 'not-real-pixel-data'], ['IEND', '']]);

    expect(ini_parse_quantity((string) ini_get('memory_limit')))->toBeGreaterThanOrEqual(512 * 1024 * 1024)
        ->and(hostileCheapRefusal($png))->toBe('image_too_large');
});

it('re-encodes a 12 megapixel phone photo inside the working budget', function (): void {
    $jpeg = hostileJpeg(4000, 3000);
    // EXIF orientation 6: the camera was held upright, the picture is stored lying on its side.
    $exif = "Exif\0\0MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnNnn', 0x0112, 3, 1, 6, 0).pack('N', 0);
    $jpeg = substr($jpeg, 0, 2).hostileSegment(0xE1, $exif).substr($jpeg, 2);

    $cost = hostileCost(fn () => (new ImageReencoder)->reencode($jpeg, new ImageLimits(downscale: true)));

    expect([$cost['result']->width, $cost['result']->height])->toBe([3000, 4000])
        ->and($cost['php'])->toBeLessThan(ImageReencoder::MAX_WORKING_BYTES / 1048576);
    if ($cost['process'] !== null) {
        expect($cost['process'])->toBeLessThan(ImageReencoder::MAX_WORKING_BYTES / 1048576);
    }
});

// ---------------------------------------------------------------------------------------------------------------
// 3. PNG: only what a picture needs reaches the decoder
// ---------------------------------------------------------------------------------------------------------------

it('does not let compressed text chunks of a PNG inflate inside the decoder', function (): void {
    // 60 text chunks of 7.9 MB each once inflated, in a file of under half a megabyte with 16 x 16 pixels.
    $text = gzcompress(str_repeat('A', 7_900_000), 9);
    $bomb = '';
    for ($i = 0; $i < 60; $i++) {
        $bomb .= hostilePngChunk('zTXt', "k{$i}\0\0".$text);
    }
    $png = hostilePngWith($bomb);
    expect(strlen($png))->toBeLessThan(600_000);

    $cost = hostileCost(fn () => (new ImageReencoder)->reencode($png, new ImageLimits));

    expect([$cost['result']->width, $cost['result']->height])->toBe([16, 16])
        ->and($cost['php'])->toBeLessThan(8.0);
    if ($cost['process'] !== null) {
        expect($cost['process'])->toBeLessThan(16.0);
    } else {
        $this->markTestIncomplete('The process high-water mark cannot be read here (not Linux): the memory outside PHP was not measured.');
    }
});

it('refuses a PNG whose structure is not that of one picture', function (Closure $png): void {
    expect(hostileCheapRefusal($png()))->toBe('image_unreadable');
})->with([
    'a chunk before the header' => [fn () => hostilePngFrom([['tEXt', 'k'.str_repeat("\0", 12)], hostileIhdr(16, 16), ...array_slice(array_map(fn (array $c): array => [$c['type'], $c['data']], hostilePngChunks(hostilePng())), 1)])],
    'two headers, small then large' => [fn () => hostilePngWith(hostileIhdr(30000, 30000))],
    'a header with a wrong checksum' => [fn () => hostilePngFrom([hostilePngChunk('IHDR', pack('NNCCCCC', 16, 16, 8, 6, 0, 0, 0), 12345), ...array_slice(array_map(fn (array $c): array => [$c['type'], $c['data']], hostilePngChunks(hostilePng())), 1)])],
    'pixel data with a wrong checksum' => [fn () => hostilePngFrom(array_map(fn (array $c): string|array => $c['type'] === 'IDAT' ? hostilePngChunk('IDAT', $c['data'], 12345) : [$c['type'], $c['data']], hostilePngChunks(hostilePng())))],
    'a header of the wrong length' => [fn () => hostilePngFrom([['IHDR', pack('NNCCCCC', 16, 16, 8, 6, 0, 0, 0).'x'], ['IDAT', 'x'], ['IEND', '']])],
    'no pixel data' => [fn () => hostilePngFrom([hostileIhdr(16, 16), ['IEND', '']])],
    'no end' => [fn () => substr(hostilePng(), 0, -12)],
    'a chunk longer than the file' => [fn () => hostilePngFrom([hostileIhdr(16, 16), pack('N', 5_000_000).'IDAT'.'short'])],
    'a critical chunk nobody knows' => [fn () => hostilePngWith(hostilePngChunk('CgBI', "\x50\x00\x20\x02"))],
    'pixel data in two places' => [fn () => hostilePngWith(hostilePngChunk('IDAT', ''), 'IEND', hostilePngWith(hostilePngChunk('tEXt', "k\0v"), 'IEND'))],
    'a palette picture with no palette' => [fn () => hostilePngFrom([hostileIhdr(16, 16, 8, 3), ['IDAT', 'x'], ['IEND', '']])],
    'a palette that is not whole colours' => [fn () => hostilePngFrom([hostileIhdr(16, 16, 8, 3), ['PLTE', 'abcd'], ['IDAT', 'x'], ['IEND', '']])],
    'a palette in a grey picture' => [fn () => hostilePngFrom([hostileIhdr(16, 16, 8, 0), ['PLTE', 'abc'], ['IDAT', 'x'], ['IEND', '']])],
    'a bit depth its colour type does not have' => [fn () => hostilePngFrom([hostileIhdr(16, 16, 4, 6), ['IDAT', 'x'], ['IEND', '']])],
    'an interlace method that does not exist' => [fn () => hostilePngFrom([hostileIhdr(16, 16, 8, 6, 2), ['IDAT', 'x'], ['IEND', '']])],
    'no width' => [fn () => hostilePngFrom([hostileIhdr(0, 16), ['IDAT', 'x'], ['IEND', '']])],
    'an end that carries data' => [fn () => hostilePngFrom([hostileIhdr(16, 16), ['IDAT', 'x'], ['IEND', 'data']])],
    'transparency after the pixel data' => [fn () => hostilePngWith(hostilePngChunk('tRNS', "\0\0\0\0\0\0"), 'IEND', hostilePngFrom([hostileIhdr(16, 16, 8, 2), ['IDAT', 'x'], ['IEND', '']]))],
]);

it('still takes the PNGs real programs write', function (Closure $png, array $pixel): void {
    $out = (new ImageReencoder)->reencode($png(), new ImageLimits);
    $got = imagecolorsforindex($image = imagecreatefromstring($out->bytes), (int) imagecolorat($image, 2, 2));

    expect([$out->width, $out->height])->toBe([16, 16])
        ->and($got)->toBe($pixel);
})->with([
    'interlaced (Adam7)' => [fn () => hostilePng(interlaced: true), ['red' => 0xCC, 'green' => 0x33, 'blue' => 0x00, 'alpha' => 0]],
    'a palette' => [fn () => hostilePng(palette: true), ['red' => 0xCC, 'green' => 0x33, 'blue' => 0x00, 'alpha' => 0]],
    'pixel data in several chunks, one after the other' => [function (): string {
        $chunks = hostilePngChunks(hostilePng());
        $out = [];
        foreach ($chunks as $chunk) {
            if ($chunk['type'] === 'IDAT') {
                array_push($out, ['IDAT', substr($chunk['data'], 0, 5)], ['IDAT', ''], ['IDAT', substr($chunk['data'], 5)]);
            } else {
                $out[] = [$chunk['type'], $chunk['data']];
            }
        }

        return hostilePngFrom($out);
    }, ['red' => 0xCC, 'green' => 0x33, 'blue' => 0x00, 'alpha' => 0]],
    'gamma, colour profile, time and text chunks around the picture' => [
        fn () => hostilePngWith(hostilePngChunk('gAMA', pack('N', 45455)).hostilePngChunk('sRGB', "\0").hostilePngChunk('tIME', pack('nCCCCC', 2027, 1, 15, 6, 0, 0)).hostilePngChunk('tEXt', "Software\0x")),
        ['red' => 0xCC, 'green' => 0x33, 'blue' => 0x00, 'alpha' => 0],
    ],
    'a see-through colour key on a true-colour picture' => [
        // The key is the colour of the top-left quarter: those pixels come out fully clear.
        fn () => hostilePngWith(hostilePngChunk('tRNS', pack('nnn', 0xCC, 0x33, 0x00))),
        ['red' => 0, 'green' => 0, 'blue' => 0, 'alpha' => 127],
    ],
]);

// ---------------------------------------------------------------------------------------------------------------
// 4. Time: a JPEG with very many scans (third finding of the review)
// ---------------------------------------------------------------------------------------------------------------
//
// A progressive JPEG is sent as scans, and for each one libjpeg goes over the whole picture again. A real encoder
// writes about 10. Nothing in the format stops a file from carrying thousands: 12 bytes a scan was measured, and
// 0.85 ms of CPU for each scan and megapixel (a 106 KB file of 4096 x 4096 with 310 scans: 4.3 s; with 65000
// scans, 2 MB: a quarter of an hour). Memory limits do not see it. So the whole file is walked here, to its end
// marker, before the decoder: scans are counted, and only what may stand between two scans is allowed there.

/** @return list<array{at: int, end: int}> every scan of a JPEG: from its FF DA to the marker after its data */
function hostileJpegScans(string $jpeg): array
{
    $scans = [];
    $at = 2;
    while ($at + 4 <= strlen($jpeg) && ord($jpeg[$at + 1]) !== 0xD9) {
        $length = (int) unpack('n', substr($jpeg, $at + 2, 2))[1];
        if (ord($jpeg[$at + 1]) !== 0xDA) {
            $at += 2 + $length;

            continue;
        }
        // In scan data FF 00 is a data byte and FF D0 to FF D7 are restart markers; any other FF xx ends the scan.
        if (preg_match('/\xFF[^\x00\xD0-\xD7]/', $jpeg, $match, PREG_OFFSET_CAPTURE, $at + 2 + $length) !== 1) {
            break;
        }
        $scans[] = ['at' => $at, 'end' => (int) $match[0][1]];
        $at = (int) $match[0][1];
    }

    return $scans;
}

/** The same JPEG with its last scan sent $times more times, or with $bytes put in front of its last scan. */
function hostileJpegMoreScans(string $jpeg, int $times, string $bytes = ''): string
{
    $scans = hostileJpegScans($jpeg);
    $last = $scans[count($scans) - 1];
    $scan = substr($jpeg, $last['at'], $last['end'] - $last['at']);

    return substr($jpeg, 0, $last['at']).$bytes.$scan.str_repeat($scan, $times).substr($jpeg, $last['end']);
}

/**
 * A grey 16 x 16 baseline JPEG with a restart marker after every block, written by hand (GD cannot write restart
 * markers): four blocks, each "DC +4, then nothing", so the picture is one flat grey.
 */
function hostileJpegWithRestarts(): string
{
    $oneCode = fn (int $class, int $symbol): string => hostileSegment(0xC4, chr($class)."\x01".str_repeat("\x00", 15).chr($symbol));

    return "\xFF\xD8"
        .hostileSegment(0xDB, "\x00".str_repeat("\x10", 64))                   // one quantisation table, all 16
        .hostileSegment(0xC0, "\x08".pack('nn', 16, 16)."\x01\x01\x11\x00")     // baseline, 16 x 16, one component
        .$oneCode(0x00, 0x03)                                                   // DC table: code 0 = "3 bits follow"
        .$oneCode(0x10, 0x00)                                                   // AC table: code 0 = end of block
        .hostileSegment(0xDD, pack('n', 1))                                     // restart after every block
        .hostileSegment(0xDA, "\x01\x01\x00\x00\x3F\x00")
        // A block is the bits 0 100 0 (DC code, the value 4, end of block), filled up with ones: 0x47.
        ."\x47\xFF\xD0\x47\xFF\xD1\x47\xFF\xD2\x47"
        ."\xFF\xD9";
}

/** A JPEG of noise, so its scan data is full of stuffed FF bytes like a real photo's. */
function hostileNoiseJpeg(bool $progressive): string
{
    mt_srand(7);
    $image = imagecreatetruecolor(96, 64);
    for ($y = 0; $y < 64; $y++) {
        for ($x = 0; $x < 96; $x++) {
            imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
        }
    }
    imageinterlace($image, $progressive);
    ob_start();
    imagejpeg($image, null, 95);

    return (string) ob_get_clean();
}

it('states how many scans a JPEG may have', function (): void {
    // A real encoder writes 10 (libjpeg's standard script, which GD uses) to about 14; three times that is room.
    expect(ImageReencoder::MAX_JPEG_SCANS)->toBe(32)
        ->and(hostileJpegScans(hostileJpeg(64, 64, progressive: true)))->toHaveCount(10)
        ->and(hostileJpegScans(hostileJpeg(64, 64)))->toHaveCount(1);
});

it('refuses a progressive JPEG with thousands of scans, fast and before the decoder', function (): void {
    // 2048 x 2048 with 1510 scans in 30 KB: 5 seconds of CPU when decoded. Its pixels alone would be 16 MB,
    // so the 8 MB of a cheap refusal also proves the decoder never started.
    $jpeg = hostileJpegMoreScans(hostileJpeg(2048, 2048, progressive: true), 1500);
    expect(strlen($jpeg))->toBeLessThan(100_000)
        ->and(hostileJpegScans($jpeg))->toHaveCount(1510);

    $started = hrtime(true);
    $reason = hostileCheapRefusal($jpeg);
    $seconds = (hrtime(true) - $started) / 1e9;

    expect($reason)->toBe('image_unreadable')
        ->and($seconds)->toBeLessThan(1.0);
});

it('refuses one scan more than the limit, and a second scan in a JPEG that has only one', function (): void {
    $progressive = hostileJpeg(64, 64, progressive: true);

    expect(hostileJpegScans(hostileJpegMoreScans($progressive, 23)))->toHaveCount(33)
        ->and(hostileCheapRefusal(hostileJpegMoreScans($progressive, 23)))->toBe('image_unreadable')
        // A baseline JPEG that carries all its components in its first scan has exactly that one scan.
        ->and(hostileCheapRefusal(hostileJpegMoreScans(hostileJpeg(), 1)))->toBe('image_unreadable');
});

it('refuses, between two scans, everything that may not stand there', function (string $between): void {
    expect(hostileCheapRefusal(hostileJpegMoreScans(hostileJpeg(64, 64, progressive: true), 0, $between)))->toBe('image_unreadable');
})->with([
    'a second frame header' => [hostileFrame(0xC2, 6000, 6000)],
    'DNL, another line count' => [hostileSegment(0xDC, pack('n', 6000))],
    'TEM' => ["\xFF\x01"],
    'a second start of image' => ["\xFF\xD8"],
    'fill bytes' => ["\xFF\xFF"],
    'a segment longer than the file' => ["\xFF\xFE\xFF\xFF"],
]);

it('refuses a JPEG that is cut short, instead of decoding the rest as grey', function (): void {
    $jpeg = hostileNoiseJpeg(progressive: false);

    expect(substr($jpeg, -2))->toBe("\xFF\xD9")
        ->and(hostileCheapRefusal(substr($jpeg, 0, -2)))->toBe('image_unreadable')
        ->and(hostileCheapRefusal(substr($jpeg, 0, intdiv(strlen($jpeg), 2))))->toBe('image_unreadable')
        // The last byte is FF: a marker with no second byte.
        ->and(hostileCheapRefusal(substr($jpeg, 0, -1)))->toBe('image_unreadable');
});

it('gives the decoder a JPEG only up to its end marker', function (): void {
    $jpeg = hostileNoiseJpeg(progressive: true);
    $shape = JpegStructure::read($jpeg.'<?php echo "TAIL"; ?>'.hostileJpeg());

    expect($shape->decodable)->toBe($jpeg)
        ->and([$shape->width, $shape->height, $shape->multiScan])->toBe([96, 64, true]);
});

it('still takes what real encoders write: stuffed bytes, restart markers, ten scans, tables between scans', function (Closure $jpeg, array $size): void {
    $out = (new ImageReencoder)->reencode($jpeg(), new ImageLimits);

    expect([$out->width, $out->height])->toBe($size);
})->with([
    'a noisy baseline photo (FF 00 in its data)' => [fn () => hostileNoiseJpeg(progressive: false), [96, 64]],
    'a noisy progressive photo (ten scans, Huffman tables between them)' => [fn () => hostileNoiseJpeg(progressive: true), [96, 64]],
    'a baseline JPEG with restart markers' => [fn () => hostileJpegWithRestarts(), [16, 16]],
    'a comment and an application block between two scans' => [fn () => hostileJpegMoreScans(hostileJpeg(64, 64, progressive: true), 0, hostileSegment(0xFE, 'between').hostileSegment(0xE5, 'app')), [64, 64]],
]);

it('reads the flat grey of the hand-written JPEG with restart markers', function (): void {
    // If the restart markers were taken for the end of the scan, the blocks after the first would be missing.
    $out = (new ImageReencoder)->reencode(hostileJpegWithRestarts(), new ImageLimits);
    $image = imagecreatefromstring($out->bytes);
    $first = imagecolorsforindex($image, (int) imagecolorat($image, 2, 2));
    $last = imagecolorsforindex($image, (int) imagecolorat($image, 13, 13));

    expect(abs($first['red'] - 136))->toBeLessThanOrEqual(3)
        ->and(abs($last['red'] - 136))->toBeLessThanOrEqual(3)
        ->and($last['green'])->toBe($last['red']);
});
