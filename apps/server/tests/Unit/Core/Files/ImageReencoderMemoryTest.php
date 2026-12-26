<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\PngStructure;

/*
 * The memory promise of ImageReencoder (independent verification of the shared base, finding B-2).
 *
 * The class promised that one re-encode never plans to use more than MAX_WORKING_BYTES (256 MiB) and that it
 * refuses first what cannot fit, because running out of memory is a fatal error no code can catch. The count
 * covered GD's pixels only. A 4096 x 4096 PNG of noise (70.8 MB) held 326 MB on top of the upload, and with a
 * lower memory_limit the request died inside the class instead of being refused. Not counted were: the class's
 * own copy of the file (and two more copies of every chunk while it was checksummed), the encoded picture in the
 * output buffer, and the further copies made while it was cut down to its pixels.
 *
 * Held here:
 * - under ANY memory_limit the answer is a picture or a refusal (`image_too_large`), never a dead process. Each
 *   limit is tried in a process of its own (tests/Fixtures/Files/reencode-under-limit.php);
 * - what is accepted stays inside MAX_WORKING_BYTES, on top of the upload the caller already holds, in PHP and
 *   in the whole process;
 * - the size of the file itself counts, so a picture whose pixels would fit is still refused when its file is so
 *   large that the copy the decoder reads from would not.
 */

function memoryPngChunk(string $type, string $data = ''): string
{
    return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
}

/** A PNG with colour and alpha at 8 bits, from its pixel data as it stands in the file. */
function memoryPng(int $width, int $height, string $pixelData): string
{
    return "\x89PNG\r\n\x1A\n".memoryPngChunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0)).memoryPngChunk('IDAT', $pixelData).memoryPngChunk('IEND');
}

/** A real PNG of noise: it does not compress, so the file is as large as its pixels (4 bytes each). */
function memoryNoisePng(int $width, int $height): string
{
    $rows = '';
    for ($y = 0; $y < $height; $y++) {
        $rows .= "\0".random_bytes($width * 4);
    }

    return memoryPng($width, $height, (string) gzcompress($rows, 1));
}

/**
 * A real JPEG of noise at quality 100, lying on its side (EXIF orientation 6, so the re-encode also turns it) and
 * with bytes after its end marker (so the decoder reads from a copy).
 */
function memoryNoiseJpeg(int $width, int $height): string
{
    $tile = imagecreatetruecolor(256, 256);
    for ($y = 0; $y < 256; $y++) {
        for ($x = 0; $x < 256; $x++) {
            imagesetpixel($tile, $x, $y, random_int(0, 0xFFFFFF));
        }
    }
    $image = imagecreatetruecolor($width, $height);
    imagesettile($image, $tile);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, IMG_COLOR_TILED);
    ob_start();
    imagejpeg($image, null, 100);
    $jpeg = (string) ob_get_clean();
    $exif = "Exif\0\0MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnNnn', 0x0112, 3, 1, 6, 0).pack('N', 0);

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2).'BYTES AFTER THE END';
}

/**
 * How a re-encode of $bytes ends under each memory_limit (in MB), each in a process of its own: `ok`,
 * `refused:<reason>`, `not started` (the limit was too low to even hold the file: not the class's doing), or
 * `DIED ...` with the fatal error.
 *
 * @param  list<int>  $limits
 * @param  int|null  $onWhite  lay it on white and bring its long side down to this
 * @return array<string, string>
 */
function memoryOutcomes(string $bytes, array $limits, ?int $onWhite = null): array
{
    $file = (string) tempnam(sys_get_temp_dir(), 'reencode');
    file_put_contents($file, $bytes);
    $script = dirname(__DIR__, 3).'/Fixtures/Files/reencode-under-limit.php';
    $outcomes = [];
    try {
        foreach ($limits as $limit) {
            $process = proc_open([PHP_BINARY, '-d', "memory_limit={$limit}M", '-d', 'display_errors=stderr', $script, $file, ...($onWhite === null ? [] : [(string) $onWhite])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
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

/**
 * What $work costs on top of what is held now: the peak inside PHP's memory_limit and the high-water mark of the
 * whole process, in MiB. `process` is null where the kernel does not tell (not Linux).
 *
 * @return array{php: float, process: float|null, result: mixed}
 */
function memoryCost(Closure $work): array
{
    $status = fn (string $key): ?float => is_readable('/proc/self/status') && preg_match('/'.$key.':\s+(\d+) kB/', (string) file_get_contents('/proc/self/status'), $match) === 1
        ? (int) $match[1] / 1024
        : null;
    gc_collect_cycles();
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

function memoryRefusal(string $bytes): string
{
    try {
        (new ImageReencoder)->reencode($bytes, new ImageLimits(downscale: true));
    } catch (FileRefused $refused) {
        return $refused->reason;
    }

    return 'accepted';
}

it('never dies for lack of memory: under any memory_limit the answer is a picture or a refusal', function (Closure $picture, array $limits, ?int $onWhite = null): void {
    $outcomes = memoryOutcomes($picture(), $limits, $onWhite);

    $died = array_filter($outcomes, fn (string $outcome): bool => str_starts_with($outcome, 'DIED'));
    $answers = array_unique(array_values(array_diff($outcomes, ['not started'])));
    sort($answers);

    expect($died)->toBe([])
        // The limits tried really cross the edge: some are too low for this picture, some are enough.
        ->and($answers)->toBe(['ok', 'refused:image_too_large']);
})->with([
    // 1536 x 1536 of noise: a 9.4 MB file, 9.4 MB of pixels to decode, 9.4 MB to write again.
    'a PNG of noise' => [fn () => memoryNoisePng(1536, 1536), range(14, 90, 4)],
    // Laid on white at its own size first, so for a moment two pictures of 9.4 MB stand beside each other.
    'a PNG of noise, on white and made smaller' => [fn () => memoryNoisePng(1536, 1536), range(14, 90, 4), 1500],
    'a JPEG of noise, to be turned, with a tail' => [fn () => memoryNoiseJpeg(1280, 1024), range(12, 56, 4)],
]);

it('re-encodes a PNG of noise near its ceiling inside the working budget, on top of the upload', function (): void {
    // 3800 x 3800 of noise, a 58 MB file: the heaviest kind of PNG, a little under what the budget allows.
    // Before: about 300 MB (the file three times over on top of GD's pixels).
    $png = memoryNoisePng(3800, 3800);
    expect(strlen($png))->toBeGreaterThan(57_000_000);

    $cost = memoryCost(fn () => (new ImageReencoder)->reencode($png, new ImageLimits));

    expect([$cost['result']->width, $cost['result']->height])->toBe([3800, 3800])
        ->and($cost['php'])->toBeLessThan(ImageReencoder::MAX_WORKING_BYTES / 1048576);
    if ($cost['process'] !== null) {
        expect($cost['process'])->toBeLessThan(ImageReencoder::MAX_WORKING_BYTES / 1048576);
    }
});

it('counts the size of the file itself: the same picture is refused when its file is too large for the budget', function (): void {
    // 4096 x 4096 fits the budget as pixels (13 bytes each and 4 MiB: 212 MiB). The decoder reads from the
    // class's own copy of the file, so 60 MB of pixel data on top does not fit (the verifier's file had 70.8 MB).
    // The pixel data here is zeros with a right checksum: the answer comes from the sizes, before it is read.
    $large = memoryPng(4096, 4096, str_repeat("\0", 60_000_000));
    $small = memoryPng(4096, 4096, str_repeat("\0", 20_000_000));

    expect(ini_parse_quantity((string) ini_get('memory_limit')))->toBeGreaterThanOrEqual(512 * 1024 * 1024)
        ->and(memoryRefusal($large))->toBe('image_too_large')
        // With a third of that the sizes pass, and the file is refused for what it is: not a pixel stream.
        ->and(memoryRefusal($small))->toBe('image_unreadable');
});

it('reads the structure of a PNG holding one copy of the file, not three', function (): void {
    // One 16 MB chunk of pixel data. Before: the chunk, the chunk again for its checksum, and the copy kept.
    $png = memoryPng(2048, 2048, str_repeat("\0", 16_000_000));

    $cost = memoryCost(fn () => strlen(PngStructure::read($png)->decodable));

    expect($cost['result'])->toBe(strlen($png))
        ->and($cost['php'])->toBeLessThan(strlen($png) / 1048576 + 3.0);
});
