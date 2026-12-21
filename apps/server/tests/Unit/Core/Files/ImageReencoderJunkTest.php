<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\JpegStructure;

/*
 * ImageReencoder against files that carry more than their picture (independent verification of the shared base,
 * finding B-1, and the cheap cases of B-4).
 *
 * B-1. A 1 x 1 PNG whose one pixel stream holds the picture and then compressed zeros was accepted, and cost
 * 2 seconds of CPU for each megabyte uploaded (8.35 MB: 17 s): after the last row libpng inflates the rest of the
 * stream through a small buffer to find its end. Nothing counted how much the pixel data inflates to.
 *
 * The whole class of file is refused here, before the decoder, and the price of refusing does not grow with the
 * junk:
 * - a PNG's pixel data must be ONE zlib stream that inflates to exactly the rows the header declares, and ends
 *   there: nothing after the picture inside the stream, nothing after the stream;
 * - it may not be larger, compressed, than the picture can need;
 * - a file may not be made of thousands of empty or tiny chunks (PNG) or segments (JPEG);
 * - the coded data of a JPEG's scans may not be larger than the picture can need (the decoder walks whatever
 *   stands between the last block and the end marker, restart marker by restart marker).
 *
 * Every file is made in the test. Cost is CPU time of this process (not wall time: the gate runs 12 processes)
 * and memory, in PHP and for the whole process.
 */

function junkPngChunk(string $type, string $data = ''): string
{
    return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
}

function junkIhdr(int $width, int $height, int $depth = 8, int $colour = 6, int $interlace = 0): string
{
    return junkPngChunk('IHDR', pack('NNCCCCC', $width, $height, $depth, $colour, 0, 0, $interlace));
}

/**
 * A PNG from its header chunk and the pieces of its pixel data, one IDAT chunk a piece.
 *
 * @param  list<string>  $idat
 */
function junkPng(string $ihdr, array $idat, string $beforePixels = ''): string
{
    return "\x89PNG\r\n\x1A\n".$ihdr.$beforePixels.implode('', array_map(fn (string $data): string => junkPngChunk('IDAT', $data), $idat)).junkPngChunk('IEND');
}

/**
 * The bytes a PNG's pixel stream inflates to, worked out the long way (not the way the class does it): every row
 * is one filter byte and its pixels; an interlaced picture is sent as seven smaller pictures (Adam7).
 */
function junkRawLength(int $width, int $height, int $depth, int $colour, int $interlace): int
{
    $channels = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$colour];
    $passes = $interlace === 1
        ? [[0, 0, 8, 8], [4, 0, 8, 8], [0, 4, 4, 8], [2, 0, 4, 4], [0, 2, 2, 4], [1, 0, 2, 2], [0, 1, 1, 2]]
        : [[0, 0, 1, 1]];
    $length = 0;
    foreach ($passes as [$x0, $y0, $dx, $dy]) {
        $columns = 0;
        for ($x = $x0; $x < $width; $x += $dx) {
            $columns++;
        }
        $rows = 0;
        for ($y = $y0; $y < $height; $y += $dy) {
            $rows++;
        }
        if ($columns > 0) {
            $length += $rows * (1 + (int) ceil($columns * $channels * $depth / 8));
        }
    }

    return $length;
}

/** A PNG of zeros (black, or clear where it has alpha) of any kind PNG allows, written by hand. */
function junkPlainPng(int $width, int $height, int $depth = 8, int $colour = 6, int $interlace = 0, int $level = 9): string
{
    $raw = str_repeat("\0", junkRawLength($width, $height, $depth, $colour, $interlace));

    return junkPng(junkIhdr($width, $height, $depth, $colour, $interlace), [(string) gzcompress($raw, $level)], $colour === 3 ? junkPngChunk('PLTE', "\x33\x66\xCC") : '');
}

/**
 * ONE valid zlib stream: $picture, then $megabytes MiB of zeros. Built from one compressed megabyte repeated, so
 * a stream that inflates to gigabytes is made in no time; the checksum at its end is worked out for the whole.
 */
function junkStreamWithZeros(string $picture, int $megabytes): string
{
    $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
    $head = (string) deflate_add($deflate, $picture, ZLIB_FULL_FLUSH);
    $megabyte = (string) deflate_add($deflate, str_repeat("\0", 1 << 20), ZLIB_FULL_FLUSH);
    $end = (string) deflate_add($deflate, '', ZLIB_FINISH);
    // Adler-32 is two sums, B over A. A zero byte leaves A as it is and adds A to B.
    ['b' => $b, 'a' => $a] = unpack('nb/na', hash('adler32', $picture, true));
    $b = ($b + (($megabytes << 20) % 65521) * $a) % 65521;

    return $head.str_repeat($megabyte, $megabytes).substr($end, 0, -4).pack('nn', $b, $a);
}

/** A real JPEG made by GD: a blue square. */
function junkJpeg(int $width = 16, int $height = 16, int $quality = 90, bool $noise = false): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, 0x3366CC);
    if ($noise) {
        mt_srand(11);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
    }
    ob_start();
    imagejpeg($image, null, $quality);

    return (string) ob_get_clean();
}

function junkRefusal(string $bytes, ?ImageLimits $limits = null): string
{
    try {
        (new ImageReencoder)->reencode($bytes, $limits ?? new ImageLimits(downscale: true));
    } catch (FileRefused $refused) {
        return $refused->reason;
    }

    return 'accepted';
}

/**
 * What $work costs: CPU seconds of this process (user and system), the peak inside PHP's memory_limit and the
 * high-water mark of the whole process, both in MB on top of what was held before. `process` is null where the
 * kernel does not tell (not Linux).
 *
 * @return array{cpu: float, php: float, process: float|null, result: mixed}
 */
function junkCost(Closure $work): array
{
    $status = fn (string $key): ?float => is_readable('/proc/self/status') && preg_match('/'.$key.':\s+(\d+) kB/', (string) file_get_contents('/proc/self/status'), $match) === 1
        ? (int) $match[1] / 1024
        : null;
    $cpu = function (): float {
        $usage = getrusage();

        return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6 + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
    };
    // Run both paths once first, so loading the classes is not counted.
    junkRefusal(junkPlainPng(2, 2));
    junkRefusal(junkJpeg(8, 8));
    gc_collect_cycles();
    $reset = @file_put_contents('/proc/self/clear_refs', '5') !== false;
    $before = $status('VmRSS');
    memory_reset_peak_usage();
    $php = memory_get_usage();
    $started = $cpu();

    $result = $work();

    $seconds = $cpu() - $started;
    $after = $status('VmHWM');

    return [
        'cpu' => $seconds,
        'php' => (memory_get_peak_usage() - $php) / 1048576,
        'process' => $reset && $before !== null && $after !== null ? $after - $before : null,
        'result' => $result,
    ];
}

/** Refused as unreadable, in under a tenth of a second of CPU and under 8 MB, in PHP and in the whole process. */
function junkExpectCheapRefusal(string $bytes): void
{
    $cost = junkCost(fn (): string => junkRefusal($bytes));

    expect($cost['result'])->toBe('image_unreadable')
        ->and($cost['cpu'])->toBeLessThan(0.1)
        ->and($cost['php'])->toBeLessThan(8.0);
    if ($cost['process'] !== null) {
        expect($cost['process'])->toBeLessThan(8.0);
    }
}

// ---------------------------------------------------------------------------------------------------------------
// PNG: the pixel stream is exactly the picture
// ---------------------------------------------------------------------------------------------------------------

it('builds its inflate bombs as valid zlib streams', function (): void {
    $pixel = "\0\xC8\x1E\x1E\xFF";

    expect(gzuncompress(junkStreamWithZeros($pixel, 2)))->toBe($pixel.str_repeat("\0", 2 << 20));
});

it('refuses a 1 x 1 PNG whose pixel stream goes on after the picture, at a price that does not grow with the junk', function (int $megabytes): void {
    // The verifier's file: one red pixel, then zeros, in one stream. 2 seconds of CPU a megabyte of file before.
    $png = junkPng(junkIhdr(1, 1), [junkStreamWithZeros("\0\xC8\x1E\x1E\xFF", $megabytes)]);

    junkExpectCheapRefusal($png);
})->with([
    '256 MB of zeros in a 0.26 MB file' => [256],
    '2 GB of zeros in a 2 MB file' => [2048],
    '8 GB of zeros in an 8 MB file' => [8192],
]);

it('refuses a complete picture followed by more data in the same stream, however little', function (): void {
    $picture = str_repeat("\0".str_repeat("\x33\x66\xCC\xFF", 16), 16);
    // Small enough to pass any limit on the compressed size: only inflating it shows the picture was over.
    $little = (string) gzcompress($picture.str_repeat("\0", 4096), 9);

    expect(junkRefusal(junkPng(junkIhdr(16, 16), [(string) gzcompress($picture, 9)])))->toBe('accepted');
    junkExpectCheapRefusal(junkPng(junkIhdr(16, 16), [$little]));
    junkExpectCheapRefusal(junkPng(junkIhdr(16, 16), [junkStreamWithZeros($picture, 2048)]));
});

it('refuses a large picture whose stream goes on, without decoding it and without inflating the junk', function (): void {
    // 2048 x 2048 of zeros is 16 KB compressed; a gigabyte of zeros behind it is one megabyte more, far less than
    // a picture of this size may honestly weigh. Before: decoded (64 MB), then two seconds of junk, then accepted.
    $png = junkPng(junkIhdr(2048, 2048), [junkStreamWithZeros(str_repeat("\0", 2048 * (1 + 2048 * 4)), 1024)]);
    expect(strlen($png))->toBeLessThan(1_200_000);

    $cost = junkCost(fn (): string => junkRefusal($png));

    expect($cost['result'])->toBe('image_unreadable')
        // The honest part (17 MB) is inflated once to count it; the gigabyte is never touched.
        ->and($cost['cpu'])->toBeLessThan(0.5)
        ->and($cost['php'])->toBeLessThan(8.0);
});

it('refuses data after the end of the pixel stream', function (Closure $png): void {
    junkExpectCheapRefusal($png());
})->with([
    'bytes after the stream, in the same chunk' => [fn () => junkPng(junkIhdr(16, 16), [gzcompress(str_repeat("\0", 16 * 65), 9).'MORE'])],
    'bytes after the stream, in the next chunk' => [fn () => junkPng(junkIhdr(16, 16), [(string) gzcompress(str_repeat("\0", 16 * 65), 9), 'MORE'])],
    // The verifier's second file: a finished stream, then a second stream of two gigabytes of zeros.
    'a second stream in the next chunk' => [fn () => junkPng(junkIhdr(16, 16), [(string) gzcompress(str_repeat("\0", 16 * 65), 9), junkStreamWithZeros('', 2048)])],
]);

it('refuses a pixel stream that is larger, compressed, than the picture can need', function (): void {
    // 16 x 16 needs 1040 bytes before compression. A megabyte of empty deflate blocks in front of it inflates to
    // nothing, so counting the inflated bytes alone would not see it.
    // Written by hand: the zlib header, 200 000 stored blocks of length 0, one last stored block with the rows.
    $rows = str_repeat("\0", 16 * 65);
    $stream = "\x78\x01".str_repeat("\x00\x00\x00\xFF\xFF", 200_000)."\x01".pack('vv', strlen($rows), strlen($rows) ^ 0xFFFF).$rows.hash('adler32', $rows, true);
    expect(gzuncompress($stream))->toBe($rows)
        ->and(strlen($stream))->toBeGreaterThan(1_000_000);

    junkExpectCheapRefusal(junkPng(junkIhdr(16, 16), [$stream]));
});

it('refuses a pixel stream that ends before the picture is complete, before the decoder allocates for it', function (): void {
    // 4096 x 4096 in the header, one row in the stream: 69 bytes that made the decoder allocate 126 MB first.
    $png = junkPng(junkIhdr(4096, 4096), [(string) gzcompress(str_repeat("\0", 1 + 4096 * 4), 9)]);
    expect(strlen($png))->toBeLessThan(200);

    junkExpectCheapRefusal($png);
});

it('refuses a PNG made of thousands of empty or tiny chunks, at a price that does not grow with them', function (Closure $png): void {
    junkExpectCheapRefusal($png());
})->with([
    '5000 empty pixel chunks' => [fn () => junkPng(junkIhdr(16, 16), [...array_fill(0, 5000, ''), (string) gzcompress(str_repeat("\0", 16 * 65), 9)])],
    '800 000 empty pixel chunks (9.6 MB)' => [fn () => "\x89PNG\r\n\x1A\n".junkIhdr(16, 16).str_repeat(junkPngChunk('IDAT'), 800_000).junkPngChunk('IDAT', (string) gzcompress(str_repeat("\0", 16 * 65), 9)).junkPngChunk('IEND')],
    '800 000 one-letter text chunks' => [fn () => "\x89PNG\r\n\x1A\n".junkIhdr(16, 16).str_repeat(junkPngChunk('tEXt', 'k'), 800_000).junkPngChunk('IDAT', (string) gzcompress(str_repeat("\0", 16 * 65), 9)).junkPngChunk('IEND')],
]);

it('still takes every kind of PNG there is: each colour type and bit depth, interlaced or not, at awkward sizes', function (): void {
    // The rows the stream must inflate to depend on all of these. The files are written here with the long sum
    // (junkRawLength); libpng decoding them proves the sum, the class accepting them proves it counts the same.
    $kinds = [[0, 1], [0, 2], [0, 4], [0, 8], [0, 16], [2, 8], [2, 16], [3, 1], [3, 2], [3, 4], [3, 8], [4, 8], [4, 16], [6, 8], [6, 16]];
    $wrong = [];
    foreach ($kinds as [$colour, $depth]) {
        foreach ([0, 1] as $interlace) {
            foreach ([[1, 1], [3, 5], [9, 2], [2, 9], [17, 33], [64, 64]] as [$width, $height]) {
                $png = junkPlainPng($width, $height, $depth, $colour, $interlace);
                $reason = junkRefusal($png, new ImageLimits);
                $decoded = @imagecreatefromstring($png);
                if ($reason !== 'accepted' || $decoded === false || imagesx($decoded) !== $width) {
                    $wrong[] = "colour {$colour}, depth {$depth}, interlace {$interlace}, {$width} x {$height}: {$reason}";
                }
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('still takes the PNGs honest encoders write', function (Closure $png, array $size): void {
    $out = (new ImageReencoder)->reencode($png(), new ImageLimits);

    expect([$out->width, $out->height])->toBe($size);
})->with([
    'pixels that do not compress, stored as they are (larger than the picture itself)' => [fn () => junkPng(junkIhdr(64, 64), [(string) gzcompress(implode('', array_map(fn (): string => "\0".random_bytes(256), range(1, 64))), 0)]), [64, 64]],
    'pixels that do not compress, coded with the fixed table (an eighth larger)' => [function (): string {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9, 'strategy' => ZLIB_FIXED]);

        return junkPng(junkIhdr(64, 64), [(string) deflate_add($deflate, implode('', array_map(fn (): string => "\0".random_bytes(256), range(1, 64))), ZLIB_FINISH)]);
    }, [64, 64]],
    'pixel data cut into one-byte chunks' => [fn () => junkPng(junkIhdr(16, 16), str_split((string) gzcompress(str_repeat("\0", 16 * 65), 9))), [16, 16]],
    'a thousand empty pixel chunks around the data' => [fn () => junkPng(junkIhdr(16, 16), [...array_fill(0, 500, ''), (string) gzcompress(str_repeat("\0", 16 * 65), 9), ...array_fill(0, 500, '')]), [16, 16]],
    'three hundred text chunks' => [fn () => junkPng(junkIhdr(16, 16), [(string) gzcompress(str_repeat("\0", 16 * 65), 9)], str_repeat(junkPngChunk('tEXt', "Comment\0x"), 300)), [16, 16]],
    'a long strip in many small chunks, as a streaming encoder writes it' => [fn () => junkPng(junkIhdr(4, 3000), str_split((string) gzcompress(implode('', array_map(fn (): string => "\0".random_bytes(16), range(1, 3000))), 6), 64)), [4, 3000]],
]);

// ---------------------------------------------------------------------------------------------------------------
// JPEG: the scans are no larger than the picture, the file is not made of segments
// ---------------------------------------------------------------------------------------------------------------

it('refuses a JPEG whose scan goes on after the picture, at a price that does not grow with the junk', function (string $junk, int $megabytes): void {
    // 16 x 16 pixels, then megabytes the decoder would walk to find the end marker (measured before: 20 MB of
    // restart markers, one second of CPU).
    $jpeg = junkJpeg();
    $jpeg = substr($jpeg, 0, -2).str_repeat($junk, intdiv($megabytes << 20, strlen($junk)))."\xFF\xD9";

    junkExpectCheapRefusal($jpeg);
})->with([
    '2 MB of restart markers' => ["\xFF\xD0", 2],
    '20 MB of restart markers' => ["\xFF\xD0", 20],
    '20 MB of zeros' => ["\x00", 20],
    '20 MB of stuffed FF bytes' => ["\xFF\x00", 20],
]);

it('refuses a JPEG made of thousands of empty segments, at a price that does not grow with them', function (int $comments): void {
    $jpeg = junkJpeg();

    junkExpectCheapRefusal(substr($jpeg, 0, 2).str_repeat("\xFF\xFE\x00\x02", $comments).substr($jpeg, 2));
})->with(['5000 empty comments' => [5000], '2.5 million empty comments (10 MB)' => [2_500_000]]);

it('still takes the JPEGs honest encoders write', function (Closure $jpeg, array $size): void {
    $out = (new ImageReencoder)->reencode($jpeg(), new ImageLimits);

    expect([$out->width, $out->height])->toBe($size);
})->with([
    // The densest honest JPEG there is: noise at quality 100.
    'noise at quality 100' => [fn () => junkJpeg(128, 96, 100, noise: true), [128, 96]],
    'three hundred comments and application blocks' => [fn () => substr($jpeg = junkJpeg(), 0, 2).str_repeat("\xFF\xFE\x00\x03x\xFF\xE5\x00\x05app", 150).substr($jpeg, 2), [16, 16]],
    'a megabyte of something else after the end marker' => [fn () => junkJpeg().str_repeat("PK\x03\x04", 1 << 18), [16, 16]],
    'a few stray bytes before the end marker' => [fn () => substr($jpeg = junkJpeg(), 0, -2)."\x00\x00\x00\x00\xFF\xD9", [16, 16]],
]);

it('gives the decoder a small JPEG without its megabytes of tail', function (): void {
    $jpeg = junkJpeg(64, 48, noise: true);

    expect(JpegStructure::read($jpeg.str_repeat("\xFF\xD0", 1 << 20))->decodable)->toBe($jpeg);
});
