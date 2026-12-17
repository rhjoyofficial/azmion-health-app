<?php

declare(strict_types=1);

use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;

/*
 * ImageReencoder against a hostile EXIF block (shared base, piece 2; fourth point of the security review). The
 * class takes anonymous uploads, and the one thing it wants from the metadata is the orientation: which way up.
 *
 * Measured before the fix, with PHP's exif extension reading the upload (probe exif_hostile.php): no exception and
 * no long run (42 ms for 12 MB of EXIF blocks), but
 * - one 64 KB block of 400 tags that all point at the same 60000 bytes made PHP hold 47 MB: the extension copies
 *   every tag's value, twice, although one number is wanted;
 * - a block with a loop, a far offset, an impossible count or a bad maker note raised a warning each time, and
 *   whether the orientation survived depended on how far the extension got before it gave up.
 *
 * So the rule is: the orientation is read here, from the first EXIF block only (one APP1 segment, 64 KB at most),
 * from its first directory only, as ONE tag: Orientation, one SHORT, 1 to 8. No pointer is followed, no value is
 * copied, nothing is handed to the extension. Anything else in the block means "no orientation", never a refusal:
 * the picture is still a picture.
 *
 * The test picture is 32 wide and 16 high. Orientation 6 (the camera was turned) gives 16 x 32; "no orientation"
 * leaves 32 x 16. Every block here is made in the test.
 */

function exifBlockSegment(int $marker, string $payload): string
{
    return "\xFF".chr($marker).pack('n', strlen($payload) + 2).$payload;
}

/** One 12-byte directory entry, big-endian. $value: the 4 value bytes (a value or an offset). */
function exifBlockEntry(int $tag, int $type, int $count, string $value): string
{
    return pack('nnN', $tag, $type, $count).str_pad($value, 4, "\0");
}

/** The entry a camera writes: Orientation, one SHORT. */
function exifBlockOrientation(int $value): string
{
    return exifBlockEntry(0x0112, 3, 1, pack('n', $value));
}

/**
 * A big-endian TIFF block: header, the first directory at 8 with $entries, the offset of the next directory, $tail.
 *
 * @param  list<string>  $entries
 * @param  int|null  $claimed  the entry count written, when it should lie
 */
function exifBlockTiff(array $entries, int $next = 0, string $tail = '', ?int $claimed = null): string
{
    return "MM\x00\x2A".pack('N', 8).pack('n', $claimed ?? count($entries)).implode('', $entries).pack('N', $next).$tail;
}

/** An APP1 EXIF segment around a TIFF block. */
function exifBlock(string $tiff): string
{
    return exifBlockSegment(0xE1, "Exif\0\0".$tiff);
}

/** A real JPEG, 32 x 16, with $segments put right after its start marker. */
function exifBlockJpeg(string ...$segments): string
{
    $image = imagecreatetruecolor(32, 16);
    imagefilledrectangle($image, 0, 0, 31, 15, 0x3366CC);
    ob_start();
    imagejpeg($image, null, 90);
    $jpeg = (string) ob_get_clean();

    return substr($jpeg, 0, 2).implode('', $segments).substr($jpeg, 2);
}

/** A block of $tags tags that all point at the same $bytes bytes: small on disk, large once every value is copied. */
function exifBlockManyCopies(int $tags, int $bytes): string
{
    $valueAt = 8 + 2 + ($tags + 1) * 12 + 4;
    $entries = [exifBlockOrientation(6)];
    for ($i = 0; $i < $tags; $i++) {
        $entries[] = exifBlockEntry(0xC000 + $i, 7, $bytes, pack('N', $valueAt));
    }

    return exifBlock(exifBlockTiff($entries, 0, str_repeat('A', $bytes)));
}

/**
 * Re-encodes, and tells what came out and every warning PHP raised on the way, silenced or not.
 *
 * @return array{size: array{int, int}, warnings: list<string>}
 */
function exifBlockReencode(string $jpeg, bool $throwOnWarning = false): array
{
    $warnings = [];
    set_error_handler(function (int $level, string $message) use (&$warnings, $throwOnWarning): bool {
        $warnings[] = $message;
        if ($throwOnWarning) {
            // The strictest host there could be: every warning is an exception, an @ in front changes nothing.
            throw new ErrorException($message, 0, $level);
        }

        return true;
    });
    try {
        $out = (new ImageReencoder)->reencode($jpeg, new ImageLimits);
    } finally {
        restore_error_handler();
    }

    return ['size' => [$out->width, $out->height], 'warnings' => $warnings];
}

const EXIF_BLOCK_TURNED = [16, 32];
const EXIF_BLOCK_AS_STORED = [32, 16];

dataset('exif blocks', function (): array {
    $six = exifBlockOrientation(6);
    // A thumbnail directory after the first one, whose picture offset and length point far away.
    $thumbnail = pack('n', 2).exifBlockEntry(0x0201, 4, 1, pack('N', 0x7FFFFF00)).exifBlockEntry(0x0202, 4, 1, pack('N', 0x7FFFFFFF)).pack('N', 0);
    // A chain of 60 sub-directories, each pointing at the next.
    $chain = '';
    $at = 8 + 2 + 2 * 12 + 4;
    for ($i = 0; $i < 60; $i++) {
        $chain .= pack('n', 1).exifBlockEntry(0x8769, 4, 1, pack('N', $at + 2 + 12 + 4)).pack('N', 0);
        $at += 2 + 12 + 4;
    }
    $make = "Canon\0";
    $makeAt = 8 + 2 + 4 * 12 + 4;
    // The same block as a camera with the other byte order writes it.
    $littleEndian = "II\x2A\x00".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, 6, 0).pack('V', 0);

    return [
        'a camera block, orientation 6' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([$six]))), EXIF_BLOCK_TURNED],
        'the other byte order (II)' => [fn (): string => exifBlockJpeg(exifBlock($littleEndian)), EXIF_BLOCK_TURNED],
        'after a JFIF block and an XMP block' => [fn (): string => exifBlockJpeg(
            exifBlockSegment(0xE0, "JFIF\0\x01\x01\0\0\x01\0\x01\0\0"),
            exifBlockSegment(0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta/>"),
            exifBlock(exifBlockTiff([$six])),
        ), EXIF_BLOCK_TURNED],
        'other tags before and after the orientation' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([
            exifBlockEntry(0x0100, 3, 1, pack('n', 32)), $six, exifBlockEntry(0x0101, 3, 1, pack('n', 16)),
        ]))), EXIF_BLOCK_TURNED],
        'no orientation tag at all' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([exifBlockEntry(0x0100, 3, 1, pack('n', 32))]))), EXIF_BLOCK_AS_STORED],
        'the first directory far outside the block' => [fn (): string => exifBlockJpeg(exifBlockSegment(0xE1, "Exif\0\0MM\x00\x2A".pack('N', 0xFFFFFF00).str_repeat("\0", 64))), EXIF_BLOCK_AS_STORED],
        'the first directory inside the TIFF header' => [fn (): string => exifBlockJpeg(exifBlockSegment(0xE1, "Exif\0\0MM\x00\x2A".pack('N', 2).str_repeat("\0", 64))), EXIF_BLOCK_AS_STORED],
        'the next directory points back at the first (a loop)' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([$six], 8))), EXIF_BLOCK_TURNED],
        'a sub-directory pointer back at the first (recursion)' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([$six, exifBlockEntry(0x8769, 4, 1, pack('N', 8))]))), EXIF_BLOCK_TURNED],
        '60 nested sub-directories' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([$six, exifBlockEntry(0x8769, 4, 1, pack('N', 8 + 2 + 2 * 12 + 4))], 0, $chain.pack('n', 0).pack('N', 0)))), EXIF_BLOCK_TURNED],
        '65535 entries claimed in a 40 byte block' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([$six], 0, '', 0xFFFF))), EXIF_BLOCK_AS_STORED],
        'a value with a count of 4 thousand million' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([$six, exifBlockEntry(0xC000, 1, 0xFFFFFFFF, pack('N', 8))]))), EXIF_BLOCK_TURNED],
        'a thumbnail whose offset and length point far away' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([$six], 8 + 2 + 12 + 4, $thumbnail))), EXIF_BLOCK_TURNED],
        'a maker note and a comment with bad offsets' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([
            exifBlockEntry(0x010F, 2, strlen($make), pack('N', $makeAt)), $six,
            exifBlockEntry(0x927C, 7, 0x00FFFFFF, pack('N', $makeAt)), exifBlockEntry(0x9286, 7, 0x00FFFFFF, pack('N', 0x00F00000)),
        ], 0, $make.str_repeat("\xFF", 200)))), EXIF_BLOCK_TURNED],
        'the orientation as text' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([exifBlockEntry(0x0112, 2, 4, "6\0\0\0")]))), EXIF_BLOCK_AS_STORED],
        'the orientation as two numbers' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([exifBlockEntry(0x0112, 3, 2, pack('nn', 6, 8))]))), EXIF_BLOCK_AS_STORED],
        'the orientation as a fraction at a far offset' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([exifBlockEntry(0x0112, 5, 1, pack('N', 0x7FFFFFF0))]))), EXIF_BLOCK_AS_STORED],
        'the orientation 9, which is not one' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([exifBlockOrientation(9)]))), EXIF_BLOCK_AS_STORED],
        'the orientation 0, which is not one' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([exifBlockOrientation(0)]))), EXIF_BLOCK_AS_STORED],
        'the orientation twice: the first one counts' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([$six, exifBlockOrientation(3)]))), EXIF_BLOCK_TURNED],
        'a first orientation that is not one, then a good one: none' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([exifBlockOrientation(9), $six]))), EXIF_BLOCK_AS_STORED],
        'the orientation only in the second directory (the thumbnail\'s)' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff(
            [exifBlockEntry(0x0100, 3, 1, pack('n', 32))], 8 + 2 + 12 + 4, pack('n', 1).$six.pack('N', 0),
        ))), EXIF_BLOCK_AS_STORED],
        'two EXIF blocks: only the first is read' => [fn (): string => exifBlockJpeg(exifBlock(exifBlockTiff([exifBlockOrientation(1)])), exifBlock(exifBlockTiff([$six]))), EXIF_BLOCK_AS_STORED],
        'an EXIF name and nothing after it' => [fn (): string => exifBlockJpeg(exifBlockSegment(0xE1, "Exif\0\0")), EXIF_BLOCK_AS_STORED],
        'a block cut inside its header' => [fn (): string => exifBlockJpeg(exifBlockSegment(0xE1, "Exif\0\0MM\x00\x2A\x00")), EXIF_BLOCK_AS_STORED],
        'a wrong TIFF number' => [fn (): string => exifBlockJpeg(exifBlockSegment(0xE1, "Exif\0\0II\x00\x00\x08\x00\x00\x00".str_repeat("\0", 32))), EXIF_BLOCK_AS_STORED],
        'a byte order that is neither' => [fn (): string => exifBlockJpeg(exifBlockSegment(0xE1, "Exif\0\0XX\x00\x2A".pack('N', 8).pack('n', 1).$six.pack('N', 0))), EXIF_BLOCK_AS_STORED],
        'a directory cut in the middle of the orientation entry' => [fn (): string => exifBlockJpeg(exifBlockSegment(0xE1, "Exif\0\0MM\x00\x2A".pack('N', 8).pack('n', 1).substr($six, 0, 9))), EXIF_BLOCK_AS_STORED],
        '1000 tags that share one 52000 byte value' => [fn (): string => exifBlockJpeg(exifBlockManyCopies(1000, 52000)), EXIF_BLOCK_TURNED],
    ];
});

it('reads the orientation, or none, and raises no warning', function (string $jpeg, array $size): void {
    $result = exifBlockReencode($jpeg);

    expect($result['size'])->toBe($size)
        ->and($result['warnings'])->toBe([]);
})->with('exif blocks');

it('gives the same answer on a host that turns every warning into an exception', function (string $jpeg, array $size): void {
    expect(exifBlockReencode($jpeg, throwOnWarning: true)['size'])->toBe($size);
})->with('exif blocks');

it('copies nothing out of the block: many tags pointing at one large value cost no memory', function (): void {
    // 64 KB on disk. The exif extension held 47 MB for 400 such tags (measured), a copy or two of each value.
    $jpeg = exifBlockJpeg(exifBlockManyCopies(1000, 52000));
    expect(strlen($jpeg))->toBeLessThan(70_000);

    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $out = (new ImageReencoder)->reencode($jpeg, new ImageLimits);
    $peak = (memory_get_peak_usage() - $before) / 1048576;

    expect([$out->width, $out->height])->toBe(EXIF_BLOCK_TURNED)
        // A 32 x 16 picture and a 64 KB file: the 4 MB of spare the budget sets aside is far more than it needs.
        ->and($peak)->toBeLessThan(4.0);
});

it('does not slow down or grow with the number of EXIF blocks', function (): void {
    // 12 MB of APP1: the large block 200 times. Only the first is read; the rest are skipped by their length.
    $many = exifBlockJpeg(...array_fill(0, 200, exifBlockManyCopies(400, 60000)));
    // 5000 small blocks of 101 tags each.
    $small = exifBlock(exifBlockTiff([exifBlockOrientation(6), ...array_map(fn (int $i): string => exifBlockEntry(0xC000 + $i, 3, 1, pack('n', $i)), range(0, 99))]));
    $numerous = exifBlockJpeg(...array_fill(0, 5000, $small));

    foreach ([$many, $numerous] as $jpeg) {
        $megabytes = strlen($jpeg) / 1048576;
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $cpu = getrusage();
        $out = (new ImageReencoder)->reencode($jpeg, new ImageLimits);
        $after = getrusage();
        $peak = (memory_get_peak_usage() - $before) / 1048576;
        $seconds = ($after['ru_utime.tv_sec'] - $cpu['ru_utime.tv_sec']) + ($after['ru_utime.tv_usec'] - $cpu['ru_utime.tv_usec']) / 1e6;

        expect([$out->width, $out->height])->toBe(EXIF_BLOCK_TURNED)
            // At most the copies of the file the walk itself makes (the bytes handed to the decoder), plus spare.
            ->and($peak)->toBeLessThan(2 * $megabytes + 4.0)
            ->and($seconds)->toBeLessThan(1.0);
    }
});

it('never hands the upload to the exif extension', function (): void {
    // The extension parses every directory, maker note and thumbnail of a file an anonymous person sent, in C.
    // The re-encoder needs one number, and reads it itself.
    $source = (string) file_get_contents((new ReflectionClass(ImageReencoder::class))->getFileName())
        .(string) file_get_contents(dirname((string) (new ReflectionClass(ImageReencoder::class))->getFileName()).'/JpegStructure.php');

    expect($source)->not->toContain('exif_read_data(')
        ->and($source)->not->toContain('exif_thumbnail(')
        ->and($source)->not->toContain('exif_imagetype(');
});
