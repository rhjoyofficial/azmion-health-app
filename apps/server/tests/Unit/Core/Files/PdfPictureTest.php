<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\PdfActiveContent;
use App\Core\Files\PdfPicture;
use Tests\Support\HostilePdf;

/*
 * A picture in a PDF may not hold more than the size it says (plan-WP-11 R13): the viewer decodes it before it looks at
 * that size, or believes the size inside. Beside each refusal stands what honest programs write. Every file is made here.
 */

const WP11KA4_GRAY = '/ColorSpace /DeviceGray /BitsPerComponent 8';

/** One page and this picture, object 5. */
function wp11ka4_picture(string $dictionary, string $data = ''): string
{
    return HostilePdf::onePage()->object(5, HostilePdf::stream($data, "/Type /XObject /Subtype /Image {$dictionary}"))->end();
}

/** A picture in Flate that decodes to this many bytes, all the same. */
function wp11ka4_flate(string $dictionary, int $bytes): string
{
    $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
    for ($data = '', $left = $bytes; $left > 0; $left -= 1048576) {
        $data .= deflate_add($deflate, str_repeat("\0", min($left, 1048576)), ZLIB_NO_FLUSH);
    }

    return wp11ka4_picture("{$dictionary} /Filter /FlateDecode", $data.deflate_add($deflate, '', ZLIB_FINISH));
}

/** LZW codes for this many equal bytes, as a real encoder writes them. */
function wp11ka4_lzw(int $bytes, int $early = 1): string
{
    [$out, $kept, $bits] = ['', 0, 0];
    $write = function (int $code, int $width) use (&$out, &$kept, &$bits): void {
        [$kept, $bits] = [($kept << $width | $code) & 0xFFFFFFFF, $bits + $width];
        while ($bits >= 8) {
            $bits -= 8;
            $out .= chr($kept >> $bits & 255);
        }
    };
    $write(256, 9);
    while ($bytes > 0) {
        // The sequences are 1, 2, 3 ... bytes long, each one new in the table when it is used.
        for ($length = 1, $next = 257, $width = 9; $bytes > 0 && $next < 4094; $length++) {
            $take = min($length, $bytes);
            $write($take === 1 ? 65 : $take + 256, $width);
            $bytes -= $take;
            $next++;
            $width = match (true) {
                $next + $early >= 2048 => 12, $next + $early >= 1024 => 11, $next + $early >= 512 => 10, default => 9
            };
        }
        $write($bytes > 0 ? 256 : 257, $width);
    }
    $write(0, 7);

    return $out;
}

/** The start of a JPEG 2000 file up to its size; $before is a box in front of the code stream. */
function wp11ka4_jpx(int $width, int $height, int $parts = 3, string $before = '', bool $boxes = true): string
{
    $size = "\xFF\x4F\xFF\x51".pack('nnNNNNNNNNn', 38 + 3 * $parts, 0, $width, $height, 0, 0, $width, $height, 0, 0, $parts);

    return ($boxes ? "\0\0\0\x0CjP  \r\n\x87\n\0\0\0\x14ftypjp2 \0\0\0\0jp2 {$before}\0\0\0\0jp2c" : '').$size.str_repeat("\7\1\1", $parts);
}

/** Seconds of processor time this process has used, which other programs on the machine do not change. */
function wp11ka4_cpu(): float
{
    $used = getrusage();
    assert($used !== false);

    return $used['ru_utime.tv_sec'] + $used['ru_stime.tv_sec'] + ($used['ru_utime.tv_usec'] + $used['ru_stime.tv_usec']) / 1e6;
}

/**
 * How many pieces a picture of 40 x 30 takes before it is refused, or null when it takes them all.
 *
 * @param  iterable<string>  $pieces
 */
function wp11ka4_refusedAt(string $codec, iterable $pieces): ?int
{
    $picture = new PdfPicture(['Width' => ['40'], 'Height' => ['30']], $codec, false);
    $read = 0;
    try {
        foreach ($pieces as $piece) {
            $read++;
            $picture->read($piece);
        }
        $picture->finish([]);
    } catch (FileRefused) {
        return $read;
    }

    return null;
}

describe('a picture that holds what its size needs', function (): void {
    it('passes', function (string $pdf): void {
        expect(HostilePdf::check($pdf))->toBeNull()
            ->and(HostilePdf::count($pdf))->toBe(1);
    })->with([
        'grey' => fn (): string => wp11ka4_flate('/Width 100 /Height 50 '.WP11KA4_GRAY, 5000),
        'three colours' => fn (): string => wp11ka4_flate('/Width 100 /Height 50 /ColorSpace /DeviceRGB /BitsPerComponent 8', 15_000),
        'four colours' => fn (): string => wp11ka4_flate('/Width 1000 /Height 500 /ColorSpace /DeviceCMYK /BitsPerComponent 8', 2_000_000),
        'a calibrated colour space' => fn (): string => wp11ka4_flate('/Width 1000 /Height 500 /ColorSpace [ /CalRGB << /WhitePoint [ 1 1 1 ] >> ] /BitsPerComponent 8', 1_500_000),
        'a colour profile kept elsewhere' => fn (): string => wp11ka4_flate('/Width 1000 /Height 500 /ColorSpace [ /ICCBased 9 0 R ] /BitsPerComponent 8', 2_000_000),
        'a colour space by reference' => fn (): string => wp11ka4_flate('/Width 1000 /Height 500 /ColorSpace 9 0 R /BitsPerComponent 8', 3_000_000),
        'six inks' => fn (): string => wp11ka4_flate('/Width 1000 /Height 500 /ColorSpace [ /DeviceN [ /C /M /Y /K /O /G ] /DeviceCMYK 9 0 R ] /BitsPerComponent 8', 3_000_000),
        'a palette of 16 colours' => fn (): string => wp11ka4_flate('/Width 1001 /Height 500 /ColorSpace [ /Indexed /DeviceRGB 15 <00> ] /BitsPerComponent 4', 250_500),
        '16 bits a colour' => fn (): string => wp11ka4_flate('/Width 1000 /Height 100 /ColorSpace /DeviceRGB /BitsPerComponent 16', 600_000),
        'a mask, one bit a pixel, no bits said' => fn (): string => wp11ka4_flate('/Width 2479 /Height 3508 /ImageMask true /Decode [ 1 0 ]', 310 * 3508),
        'one predictor byte a row' => fn (): string => wp11ka4_flate('/Width 10 /Height 9000 '.WP11KA4_GRAY.' /DecodeParms << /Predictor 15 /Colors 1 /Columns 10 >>', 99_000),
        'a line end behind the pixels' => fn (): string => wp11ka4_flate('/Width 10 /Height 10 '.WP11KA4_GRAY, 102),
        'less than it needs' => fn (): string => wp11ka4_flate('/Width 100 /Height 50 '.WP11KA4_GRAY, 10),
        'A4 in colour at 600 dpi' => fn (): string => wp11ka4_flate('/Width 4960 /Height 7016 /ColorSpace /DeviceRGB /BitsPerComponent 8', 104_398_080),
        'an empty picture, as some programs write one' => fn (): string => wp11ka4_flate('/Width 0 /Height 0 '.WP11KA4_GRAY, 0),
        'no filter' => fn (): string => wp11ka4_picture('/Width 2 /Height 1 '.WP11KA4_GRAY, 'ab'),
        'run lengths' => fn (): string => wp11ka4_picture('/Width 100 /Height 128 '.WP11KA4_GRAY.' /Filter /RunLengthDecode', str_repeat("\x81a", 100)."\x80"),
        'LZW' => fn (): string => wp11ka4_picture('/Width 1000 /Height 1000 '.WP11KA4_GRAY.' /Filter /LZWDecode', wp11ka4_lzw(1_000_000)),
        'LZW, codes that grow late' => fn (): string => wp11ka4_picture('/Width 1000 /Height 1000 '.WP11KA4_GRAY.' /Filter /LZWDecode /DecodeParms << /EarlyChange 0 >>', wp11ka4_lzw(1_000_000, 0)),
        'a photo' => fn (): string => wp11ka4_picture('/Width 4000 /Height 3000 /Filter /DCTDecode', HostilePdf::jpeg(4000, 3000)),
        'a photo of 50 million pixels' => fn (): string => wp11ka4_picture('/Width 8160 /Height 6120 /Filter /DCTDecode', HostilePdf::jpeg(8160, 6120)),
        'a photo that fills its last blocks' => fn (): string => wp11ka4_picture('/Width 1080 /Height 1917 /Filter /DCTDecode', HostilePdf::jpeg(1088, 1920)),
        'a photo smaller inside' => fn (): string => wp11ka4_picture('/Width 200 /Height 200 /Filter /DCTDecode', HostilePdf::jpeg(100, 100)),
        'a photo behind much camera data, tables and bytes in front' => fn (): string => wp11ka4_picture('/Width 40 /Height 30 /Filter /DCTDecode',
            "\r\n\xFF\xD8".str_repeat("\xFF\xE1\xFF\xFF".str_repeat('a', 65_533), 4)."\xFF\xDB\0\x43\0".str_repeat('a', 64).substr(HostilePdf::jpeg(40, 30), 2)),
        'a photo with filling bytes before its parts, the first behind camera data with a small picture in it' => fn (): string => wp11ka4_picture('/Width 40 /Height 30 /Filter /DCTDecode',
            "\xFF\xD8\xFF\xFF\xFF\xE1\0\x40".str_pad('Exif'.HostilePdf::jpeg(16, 12), 62, 'a')."\xFF\xFF\xFF\xDB\0\x43\0".str_repeat('a', 64)."\xFF".substr(HostilePdf::jpeg(40, 30), 2).'data'),
        'a photo with a long run of filling, across two pieces of the file' => fn (): string => wp11ka4_picture('/Width 40 /Height 30 /Filter /DCTDecode',
            "\xFF\xD8\xFF\xFE\xF0\0".str_repeat('a', 61_438).str_repeat("\xFF", 9000).substr(HostilePdf::jpeg(40, 30), 2)),
        'a photo whose height comes at the end' => fn (): string => wp11ka4_picture('/Width 40 /Height 30 /Filter /DCTDecode', HostilePdf::jpeg(40, 0)."data\xFF\xDC\0\4\0\x1E\xFF\xD9"),
        'JPEG 2000' => fn (): string => wp11ka4_picture('/Width 400 /Height 300 /Filter /JPXDecode', wp11ka4_jpx(400, 300)),
        'JPEG 2000 without boxes' => fn (): string => wp11ka4_picture('/Width 400 /Height 300 /Filter /JPXDecode', wp11ka4_jpx(400, 300, boxes: false)),
        'JPEG 2000 behind a colour profile' => fn (): string => wp11ka4_picture('/Width 400 /Height 300 /Filter /JPXDecode', wp11ka4_jpx(400, 300, before: pack('N', 100_008).'jp2h'.str_repeat('a', 100_000))),
        'fax' => fn (): string => wp11ka4_picture('/Width 1728 /Height 2200 /ImageMask true /Filter /CCITTFaxDecode /DecodeParms << /K -1 /Columns 1728 /Rows 2200 >>', "\0\x10\1"),
        'fax, rows not said' => fn (): string => wp11ka4_picture('/Width 1728 /Height 2200 /BitsPerComponent 1 /Filter [ /CCITTFaxDecode ] /DecodeParms [ << /K -1 /Columns 1728 /Rows 0 >> ]', "\0\x10\1"),
        'JBIG2' => fn (): string => wp11ka4_picture('/Width 1728 /Height 2200 /BitsPerComponent 1 /Filter /JBIG2Decode', 'x'),
        // The survey of real files found some: a filter that makes a picture is enough, and is read as one.
        'a soft mask that does not say it is a picture' => fn (): string => HostilePdf::onePage()->object(5, HostilePdf::stream(HostilePdf::jpeg(), '/Width 8 /Height 8 /Filter /DCTDecode'))->end(),
        'JBIG2, with what the pages of a scan share' => fn (): string => HostilePdf::onePage()->object(6, HostilePdf::stream("\0\0\0\0\0\1\0\0\0\x12"))
            ->object(5, HostilePdf::stream('x', '/Subtype /Image /Width 1728 /Height 2200 /BitsPerComponent 1 /Filter [ /JBIG2Decode ] /DecodeParms [ << /JBIG2Globals 6 0 R >> ]'))->end(),
    ]);
});

describe('a picture that holds more, or does not say its size', function (): void {
    it('is refused', function (string $pdf): void {
        expect(HostilePdf::check($pdf))->toBe('pdf_unreadable')
            ->and(HostilePdf::count($pdf))->toBe('pdf_unreadable');
    })->with([
        'grey' => fn (): string => wp11ka4_flate('/Width 100 /Height 50 '.WP11KA4_GRAY, 7000),
        'one pixel that grows to 40 MB' => fn (): string => wp11ka4_flate('/Width 1 /Height 1 '.WP11KA4_GRAY, 40 * 1048576),
        'a palette that holds full colours' => fn (): string => wp11ka4_flate('/Width 100 /Height 500 /ColorSpace [ /Indexed /DeviceRGB 255 <00> ] /BitsPerComponent 8', 150_000),
        'a mask that holds bytes' => fn (): string => wp11ka4_flate('/Width 100 /Height 500 /ImageMask true', 50_000),
        'three inks said, six held' => fn (): string => wp11ka4_flate('/Width 1000 /Height 50 /ColorSpace [ /DeviceN [ /C /M /Y ] /DeviceCMYK 9 0 R ] /BitsPerComponent 8', 300_000),
        'as text' => fn (): string => wp11ka4_picture('/Width 10 /Height 10 '.WP11KA4_GRAY.' /Filter [ /ASCIIHexDecode /FlateDecode ]', bin2hex((string) gzcompress(str_repeat("\0", 5000))).'>'),
        'run lengths' => fn (): string => wp11ka4_picture('/Width 100 /Height 128 '.WP11KA4_GRAY.' /Filter /RunLengthDecode', str_repeat("\x81a", 120)),
        'run lengths as text' => fn (): string => wp11ka4_picture('/Width 100 /Height 128 '.WP11KA4_GRAY.' /Filter [ /AHx /RL ]', str_repeat('8161', 120).'>'),
        'run lengths as text, too many only by the last digit' => fn (): string => wp11ka4_picture('/Width 100 /Height 1 '.WP11KA4_GRAY.' /Filter [ /AHx /RL ]', str_repeat('8161', 8).'9>'),
        'LZW' => fn (): string => wp11ka4_picture('/Width 100 /Height 100 '.WP11KA4_GRAY.' /Filter /LZWDecode', wp11ka4_lzw(1_000_000)),
        'LZW with a code that is not known yet' => fn (): string => wp11ka4_picture('/Width 100 /Height 100 '.WP11KA4_GRAY.' /Filter /LZWDecode', "\x80\x3F\xFF\xFF"),
        'LZW that changes early in a way nobody knows' => fn (): string => wp11ka4_picture('/Width 1000 /Height 1000 '.WP11KA4_GRAY.' /Filter /LZWDecode /DecodeParms << /EarlyChange 2 >>', wp11ka4_lzw(1000)),
        'a photo' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode', HostilePdf::jpeg(16_000, 16_000)),
        'a photo that is only wider' => fn (): string => wp11ka4_picture('/Width 100 /Height 100 /Filter /DCTDecode', HostilePdf::jpeg(200, 100)),
        'a photo with a second, larger height' => fn (): string => wp11ka4_picture('/Width 40 /Height 30 /Filter /DCTDecode', HostilePdf::jpeg(40, 30)."data\xFF\xDC\0\4\xFF\xFF"),
        'the same, across two pieces of the file' => fn (): string => wp11ka4_picture('/Width 40 /Height 30 /Filter /DCTDecode', HostilePdf::jpeg(40, 30).str_repeat('a', 200_000)."\xFF\xDC\0\4\xFF\xFF".str_repeat('a', 9)),
        'a photo whose later height is longer than one' => fn (): string => wp11ka4_picture('/Width 40 /Height 30 /Filter /DCTDecode', HostilePdf::jpeg(40, 30)."data\xFF\xDC\0\5\0\x1Edata"),
        'a photo with no size inside' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode', "\xFF\xD8"."\xFF\xDB\0\x43\0".str_repeat('a', 64).substr(HostilePdf::jpeg(), 21)),
        'a photo with two sizes' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode', substr(HostilePdf::jpeg(), 0, 21).substr(HostilePdf::jpeg(), 2)),
        // The viewer looks for the next marker inside a part when none follows it, and reads a table to its own end.
        'a photo that hides another size in camera data' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode',
            "\xFF\xD8\xFF\xE1\0\x15".substr(HostilePdf::jpeg(16_000, 16_000), 2, 19)."\xFF".substr(HostilePdf::jpeg(), 2)),
        'a photo that hides another height behind filling' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode',
            "\xFF\xD8\xFF\xFE\0\x08\xFF\xDC\0\4\xFF\xF0\xFF".substr(HostilePdf::jpeg(), 2)),
        'a photo that hides another size behind filling, far from it' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode',
            "\xFF\xD8\xFF\xFE\0\x05abc\xFF".substr(HostilePdf::jpeg(), 2)."\xFF\xD9".str_repeat('a', 200_000).substr(HostilePdf::jpeg(16_000, 16_000), 2)),
        'a photo with more filling than anybody writes' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode', "\xFF\xD8".str_repeat("\xFF", 70_000).substr(HostilePdf::jpeg(), 2)),
        'a photo that hides another size behind a short table' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode',
            "\xFF\xD8\xFF\xDB\0\3\0\xFF\xE1\0\x53".str_repeat('a', 60).substr(HostilePdf::jpeg(16_000, 16_000), 2, 19).'aa'.substr(HostilePdf::jpeg(), 2)),
        'a photo that hides another size behind a short code table' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode',
            "\xFF\xD8\xFF\xC4\0\3\0".substr(HostilePdf::jpeg(), 2)),
        'a photo whose data starts elsewhere than it says' => fn (): string => wp11ka4_picture('/Width 40 /Height 30 /Filter /DCTDecode',
            str_replace("\xFF\xDA\0\x0C\3", "\xFF\xDA\0\x0C\1", HostilePdf::jpeg(40, 30)).'data'),
        'a photo that is none' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode', 'no photo at all'),
        'a photo with other bytes between its parts' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /DCTDecode', "\xFF\xD8ab".substr(HostilePdf::jpeg(), 2)),
        'a photo in Flate' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter [ /FlateDecode /DCTDecode ]', (string) gzcompress(HostilePdf::jpeg(16_000, 16_000))),
        'a photo as text' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter [ /ASCIIHexDecode /DCTDecode ]', bin2hex(HostilePdf::jpeg(16_000, 16_000)).'>'),
        'JPEG 2000' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter /JPXDecode', wp11ka4_jpx(16_000, 16_000)),
        'JPEG 2000 with another size in front, larger' => fn (): string => wp11ka4_picture('/Width 400 /Height 300 /Filter /JPXDecode', wp11ka4_jpx(400, 300, before: "\0\0\0\x3Axml \xFF\x51".pack('nnNNNN', 47, 0, 60_000, 60_000, 0, 0).str_repeat("\1", 28))),
        'JPEG 2000 with another size in front, the real one larger' => fn (): string => wp11ka4_picture('/Width 400 /Height 300 /Filter /JPXDecode', wp11ka4_jpx(60_000, 60_000, before: "\0\0\0\x3Axml \xFF\x51".pack('nnNNNN', 47, 0, 400, 300, 0, 0).str_repeat("\0", 16)."\0\3".str_repeat("\1", 10))),
        'JPEG 2000 with no size near its start' => fn (): string => wp11ka4_picture('/Width 400 /Height 300 /Filter /JPXDecode', wp11ka4_jpx(400, 300, before: pack('N', 2_000_008).'free'.str_repeat('a', 2_000_000))),
        'JPEG 2000 that is none' => fn (): string => wp11ka4_picture('/Width 400 /Height 300 /Filter /JPXDecode', str_repeat('no picture', 10)),
        'JPEG 2000 cut off' => fn (): string => wp11ka4_picture('/Width 400 /Height 300 /Filter /JPXDecode', substr(wp11ka4_jpx(400, 300), 0, 60)),
        'fax with more columns' => fn (): string => wp11ka4_picture('/Width 100 /Height 100 /ImageMask true /Filter /CCITTFaxDecode /DecodeParms << /K -1 /Columns 65535 >>', 'x'),
        'fax with more rows' => fn (): string => wp11ka4_picture('/Width 100 /Height 100 /ImageMask true /Filter [ /ASCIIHexDecode /CCITTFaxDecode ] /DecodeParms [ null << /K -1 /Columns 100 /Rows 65535 >> ]', '78>'),
        'no width' => fn (): string => wp11ka4_flate('/Height 50 '.WP11KA4_GRAY, 10),
        'no height, and no filter' => fn (): string => wp11ka4_picture('/Width 50 '.WP11KA4_GRAY, 'a'),
        'a width by reference' => fn (): string => wp11ka4_flate('/Width 9 0 R /Height 50 '.WP11KA4_GRAY, 10),
        'a width that is no whole number' => fn (): string => wp11ka4_flate('/Width 50.0 /Height 50 '.WP11KA4_GRAY, 10),
        'a negative height' => fn (): string => wp11ka4_flate('/Width 50 /Height -50 '.WP11KA4_GRAY, 10),
        'an empty picture that holds bytes' => fn (): string => wp11ka4_flate('/Width 0 /Height 0 '.WP11KA4_GRAY, 5000),
        'an empty photo' => fn (): string => wp11ka4_picture('/Width 0 /Height 0 /Filter /DCTDecode', HostilePdf::jpeg()),
        'a height of 0' => fn (): string => wp11ka4_flate('/Width 50 /Height 0 '.WP11KA4_GRAY, 0),
        'no number of bits' => fn (): string => wp11ka4_flate('/Width 50 /Height 50 /ColorSpace /DeviceGray', 10),
        'a number of bits nobody has' => fn (): string => wp11ka4_flate('/Width 50 /Height 50 /ColorSpace /DeviceGray /BitsPerComponent 800', 10),
        'a short key beside the long one' => fn (): string => wp11ka4_flate('/Width 50 /W 60000 /Height 50 '.WP11KA4_GRAY, 10),
        'a short key for the mask' => fn (): string => wp11ka4_flate('/Width 50 /Height 50 /IM true '.WP11KA4_GRAY, 10),
        'a filter only some viewers know' => fn (): string => wp11ka4_picture('/Width 50 /Height 50 '.WP11KA4_GRAY.' /Filter /BrotliDecode', 'x'),
        'a filter behind the photo' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter [ /DCTDecode /FlateDecode ]', HostilePdf::jpeg()),
        'a photo behind run lengths' => fn (): string => wp11ka4_picture('/Width 8 /Height 8 /Filter [ /RunLengthDecode /DCTDecode ]', "\x14".HostilePdf::jpeg()),
        'a soft mask that does not say it is a picture' => fn (): string => HostilePdf::onePage()->object(5, HostilePdf::stream(HostilePdf::jpeg(16_000, 16_000), '/Width 8 /Height 8 /Filter /DCTDecode'))->end(),
        'JBIG2 whose shared data grows past the limit of a stream' => fn (): string => HostilePdf::onePage()->object(6, HostilePdf::stream(str_repeat("\0", 33 * 1048576), deflate: true))
            ->object(5, HostilePdf::stream('x', '/Subtype /Image /Width 100 /Height 100 /BitsPerComponent 1 /Filter /JBIG2Decode /DecodeParms << /JBIG2Globals 6 0 R >>'))->end(),
        'JBIG2 whose shared data stands behind two filters that grow' => fn (): string => HostilePdf::onePage()->object(6, HostilePdf::stream((string) gzcompress((string) gzcompress('x')), '/Filter [ /FlateDecode /FlateDecode ]'))
            ->object(5, HostilePdf::stream('x', '/Subtype /Image /Width 100 /Height 100 /BitsPerComponent 1 /Filter /JBIG2Decode /DecodeParms << /JBIG2Globals 6 0 R >>'))->end(),
        'filter parameters given two times' => fn (): string => wp11ka4_flate('/Width 50 /Height 50 '.WP11KA4_GRAY.' /DP << /Predictor 1 >> /DecodeParms << /Predictor 1 >>', 10),
    ]);

    it('is refused with words that help when it is honest, but larger than the viewer can draw', function (string $pdf): void {
        expect(HostilePdf::check($pdf))->toBe('pdf_picture_too_large')
            ->and(HostilePdf::count($pdf))->toBe('pdf_picture_too_large')
            ->and(PdfActiveContent::check(HostilePdf::open($pdf))?->getMessage())->toContain('300 dpi');
    })->with([
        'more than any picture may' => fn (): string => wp11ka4_flate('/Width 10000 /Height 10000 /ColorSpace /DeviceRGB /BitsPerComponent 8', 160_000_001),
        'a photo over the limit' => fn (): string => wp11ka4_picture('/Width 12000 /Height 9000 /Filter /DCTDecode', HostilePdf::jpeg(12_000, 9000)),
        'JPEG 2000 with too many parts' => fn (): string => wp11ka4_picture('/Width 1000 /Height 1000 /Filter /JPXDecode', wp11ka4_jpx(1000, 1000, 1000)),
        'JPEG 2000 with a palette of 200 colours' => fn (): string => wp11ka4_picture('/Width 1000 /Height 1000 /Filter /JPXDecode', wp11ka4_jpx(1000, 1000, 1, "\0\0\0\x13jp2h\0\0\0\x0Bpclr\1\0\xC8")),
        'JPEG 2000 with a small palette in a comment and the real one behind it' => fn (): string => wp11ka4_picture('/Width 5000 /Height 5000 /Filter /JPXDecode',
            wp11ka4_jpx(5000, 5000, 1, "\0\0\0\x0Fxml pclr\0\1\1\0\0\0\x13jp2h\0\0\0\x0Bpclr\1\0\xC8")),
        'more pixels than can be drawn' => fn (): string => wp11ka4_picture('/Width 60000 /Height 60000 /ImageMask true /Filter /JBIG2Decode', 'x'),
    ]);

    it('is refused when all pictures of the file together hold too much', function (): void {
        $picture = '/Type /XObject /Subtype /Image /Width 10000 /Height 15000 '.WP11KA4_GRAY;
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        for ($data = '', $i = 0; $i < 150; $i++) {
            $data .= deflate_add($deflate, str_repeat("\0", 1_000_000), ZLIB_NO_FLUSH);
        }
        $stream = HostilePdf::stream($data.deflate_add($deflate, '', ZLIB_FINISH), "{$picture} /Filter /FlateDecode");
        $file = HostilePdf::onePage();
        for ($n = 0; $n < 5; $n++) {
            $file->object(10 + $n, $stream);
        }

        expect(HostilePdf::check($file->end()))->toBeNull()
            ->and(HostilePdf::check($file->object(99, $stream)->end()))->toBe('pdf_picture_too_large');
    });
});

it('finds a later height of a photo split anywhere across two 64 KiB reads', function (int $before): void {
    $photo = fn (int $data): string => wp11ka4_picture('/Width 40 /Height 30 /Filter /DCTDecode',
        HostilePdf::jpeg(40, 30).str_repeat('a', $data)."\xFF\xDC\0\4\xFF\xFF".str_repeat('a', 70_000 - $data));
    $at = (int) strpos($photo(0), "\xFF\xDC\0\4");

    // The file is as long for every $data, so the marker starts $before bytes in front of the end of the first read. The
    // last 8 bytes of a read wait for the next one, so the picture is cut 8 bytes before it.
    expect(HostilePdf::check($photo(65536 - $at - $before)))->toBe('pdf_unreadable');
})->with(range(0, 15));

it('finds a later height wherever the pieces of a photo end', function (string $later, ?string $behind): void {
    $photo = HostilePdf::jpeg(40, 30)."data{$later}";
    $places = range(strlen($photo) - strlen($later) - 1, strlen($photo) - 1);

    foreach ($places as $at) {
        expect(wp11ka4_refusedAt('DCTDecode', [substr($photo, 0, $at), substr($photo, $at).$behind]))->toBe(2, "cut at byte {$at}");
    }
    expect(wp11ka4_refusedAt('DCTDecode', str_split($photo.$behind)))->not->toBeNull('one byte at a time');
})->with([
    'a sound length' => ["\xFF\xDC\0\4\xFF\xF0", 'data'],
    // The viewer passes over the length unread, so its bytes may look like the end of the picture.
    'a length that looks like the end' => ["\xFF\xDC\xFF\xD9\xFF\xF0", 'data'],
    'a length that looks like the end, a sound height' => ["\xFF\xDC\xFF\xD9\0\x1E", "\xFF\xDC\0\4\xFF\xF0"],
    'behind a restart and stuffed bytes' => ["\xFF\0\xFF\xD0\xFF\xFF\xDC\0\4\xFF\xF0", 'data'],
]);

it('takes a sound later height wherever the pieces of a photo end', function (): void {
    $photo = HostilePdf::jpeg(40, 0)."data\xFF\0\xFF\xD3data\xFF\xDC\0\4\0\x1E\xFF\xD9 behind \xFF\xDC\xFF\xFF\xFF\xFF";

    foreach (range(1, strlen($photo) - 1) as $at) {
        expect(wp11ka4_refusedAt('DCTDecode', [substr($photo, 0, $at), '', substr($photo, $at)]))->toBeNull("cut at byte {$at}");
    }
});

/**
 * What a picture of 40 x 30 with this JPEG is answered, as it stands and behind Flate.
 *
 * @return list<string|null>
 */
function wp11ka4_photo(string $jpeg): array
{
    return [
        HostilePdf::check(wp11ka4_picture('/Width 40 /Height 30 /Filter /DCTDecode', $jpeg)),
        HostilePdf::check(wp11ka4_picture('/Width 40 /Height 30 /Filter [ /FlateDecode /DCTDecode ]', (string) gzcompress($jpeg))),
    ];
}

it('refuses a photo that ends inside a later height', function (int $bytes): void {
    expect(wp11ka4_photo(HostilePdf::jpeg(40, 30).'data'.substr("\xFF\xDC\0\4\0\x1E", 0, $bytes)))->toBe(['pdf_unreadable', 'pdf_unreadable']);
})->with(range(2, 5));

it('refuses a photo that ends inside a size where the viewer looks everywhere', function (string $size, int $bytes): void {
    // Filling behind camera data, see "a photo with filling bytes before its parts"; the first scan has ended.
    $photo = "\xFF\xD8\xFF\xE1\0\x06Exif\xFF".substr(HostilePdf::jpeg(40, 30), 2)."data\xFF\xD9";

    expect(wp11ka4_photo($photo.substr($size, 0, $bytes)))->toBe(['pdf_unreadable', 'pdf_unreadable'])
        ->and(wp11ka4_photo($photo))->toBe([null, null]);
})->with([
    ...array_map(fn (int $bytes): array => ["\xFF\xDC\0\4\0\x1E", $bytes], range(2, 5)),
    ...array_map(fn (int $bytes): array => ["\xFF\xC0\0\x11\x08\0\x1E\0\x28\3", $bytes], range(2, 9)),
]);

it('refuses a photo that ends inside a second frame header', function (): void {
    expect(wp11ka4_photo(substr(HostilePdf::jpeg(40, 30), 0, 21)."\xFF\xFF\xC2\0\x11\x08\xFF\xFF\xFF\xFF\3"))->toBe(['pdf_unreadable', 'pdf_unreadable']);
});

it('takes a photo that is cut off anywhere else', function (string $jpeg): void {
    expect(wp11ka4_photo($jpeg))->toBe([null, null]);
})->with([
    'in its data' => fn (): string => HostilePdf::jpeg(40, 30).'data',
    'at a byte FF of its data' => fn (): string => HostilePdf::jpeg(40, 30)."data\xFF",
    'behind a restart' => fn (): string => HostilePdf::jpeg(40, 30)."data\xFF\xD3",
    'before its data' => fn (): string => substr(HostilePdf::jpeg(40, 30), 0, 21),
    'inside its tables' => fn (): string => substr(HostilePdf::jpeg(40, 30), 0, 21)."\xFF\xC4\0\x1F\0",
    'behind a later height and the end' => fn (): string => HostilePdf::jpeg(40, 0)."data\xFF\xDC\0\4\0\x1E\xFF\xD9",
]);

it('takes a JPEG 2000 picture in pieces of one byte', function (): void {
    $box = pack('N', 20).'free'.str_repeat('a', 12);

    expect(wp11ka4_refusedAt('JPXDecode', str_split(wp11ka4_jpx(40, 30, before: str_repeat($box, 40)))))->toBeNull()
        ->and(wp11ka4_refusedAt('JPXDecode', str_split(wp11ka4_jpx(400, 300, before: str_repeat($box, 40)))))->not->toBeNull();
});

it('gives up on a JPEG 2000 picture with more boxes than any program writes', function (): void {
    $start = substr(wp11ka4_jpx(40, 30), 0, 32);

    expect(wp11ka4_refusedAt('JPXDecode', [$start, ...array_fill(0, 3000, "\0\0\0\x08free")]))->toBeLessThan(1200);
});

it('reads each box of a JPEG 2000 picture once, however small the pieces are', function (): void {
    // The boxes, then one long box in 5,000 pieces: neither what stands in front of it nor its length may cost for each.
    $time = function (int $boxes, int $length): float {
        $start = substr(wp11ka4_jpx(40, 30), 0, 32).str_repeat("\0\0\0\x08free", $boxes).pack('N', $length).'free';
        $began = wp11ka4_cpu();
        wp11ka4_refusedAt('JPXDecode', [$start, ...array_fill(0, 5000, 'a')]);

        return wp11ka4_cpu() - $began;
    };
    $time(1, 6000);

    expect($time(900, 900_000) / max($time(1, 6000), 0.02))->toBeLessThan(8.0);
});

it('counts the row a predictor writes for each stream', function (): void {
    $stream = HostilePdf::stream((string) gzcompress("\0BT ET"), '/Filter /FlateDecode /DecodeParms << /Predictor 12 /Columns 30000000 >>');
    $file = HostilePdf::onePage()->object(5, $stream)->object(6, $stream);

    expect(HostilePdf::check($file->end()))->toBeNull()
        ->and(HostilePdf::check($file->object(7, $stream)->end()))->toBe('pdf_unreadable');
});

it('refuses a predictor that writes a longer row than its stream may hold', function (string $dictionary, ?string $answer): void {
    $pdf = HostilePdf::onePage()->object(5, HostilePdf::stream((string) gzcompress("\0BT ET"), "/Filter /FlateDecode {$dictionary}"))->end();

    expect(HostilePdf::check($pdf))->toBe($answer);
})->with([
    'page content, a sound row' => ['/DecodeParms << /Predictor 12 /Columns 5 >>', null],
    'page content, 500 MB' => ['/DecodeParms << /Predictor 2 /Columns 500000000 >>', 'pdf_unreadable'],
    'the same by its colours' => ['/DecodeParms [ << /Predictor 12 /Colors 500000000 >> ]', 'pdf_unreadable'],
    'the same by a short key' => ['/DP << /Predictor 12 /Columns 5 /BPC 4000000000 >>', 'pdf_unreadable'],
    'no whole number' => ['/DecodeParms << /Predictor 12 /Columns 5e9 >>', 'pdf_unreadable'],
    'a picture, a sound row' => ['/Subtype /Image /Width 5 /Height 1 '.WP11KA4_GRAY.' /DecodeParms << /Predictor 15 /Columns 5 >>', null],
    'a picture, 20 MB for five pixels' => ['/Subtype /Image /Width 5 /Height 1 '.WP11KA4_GRAY.' /DecodeParms << /Predictor 15 /Columns 20000000 >>', 'pdf_unreadable'],
]);
