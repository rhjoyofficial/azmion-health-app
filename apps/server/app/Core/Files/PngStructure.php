<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Reads the chunks of a PNG strictly and gives the decoder only the ones a picture needs: IHDR, PLTE (palette
 * pictures), tRNS (the see-through colours), IDAT and IEND (security review of the shared base).
 *
 * Why: libpng (inside GD) reads every chunk it knows. Compressed text (zTXt, iTXt) and colour profiles (iCCP) are
 * inflated and kept, up to 8 MB each, about 1000 of them, in libpng's own memory, outside PHP's memory_limit:
 * a 0.4 MB file of 16 x 16 pixels with 60 text chunks made the process hold 467 MB. None of it is ever looked at
 * here, so none of it reaches the decoder, and nothing after IEND does either.
 *
 * And the size that is checked must be the size the decoder allocates for: the header is the first chunk, there
 * is one of it, its checksum is right, and its numbers are ones PNG allows.
 *
 * Refused (`image_unreadable`): a first chunk that is not a 13 byte IHDR; a second IHDR; a size of 0; a bit depth
 * the colour type does not have; a compression, filter or interlace method that does not exist; a wrong checksum
 * on a chunk that is kept; a chunk longer than the file; a critical chunk nobody knows (CgBI of an iOS-packed PNG
 * too); a palette that is missing, double, misplaced, not whole colours or in a grey picture; see-through colours
 * that are double, after the pixel data, of the wrong length or a colour key GD does not compare whole (keyFits());
 * pixel data that is missing or in two places; no IEND, or an IEND with data. Other ancillary chunks (text, time, gamma, colour
 * profile, EXIF, animation frames) are simply left out.
 *
 * And the pixel data must be no more than the picture (independent verification, finding B-1). After the last row
 * libpng inflates whatever is left of the stream through a small buffer to find its end: a 1 x 1 PNG followed by
 * compressed zeros in the same stream cost 2 seconds of CPU for each megabyte of file (8 MB: 17 s) and was accepted.
 * Three rules, each refusing at the first byte too many, so the price of a refusal does not grow with the junk:
 * - compressed, the pixel data is at most what the header's rows can need: the rows themselves, a quarter more
 *   and 1 KiB (rows that do not compress are stored 5 bytes a 64 KiB block larger, or an eighth larger with the
 *   fixed code table). Checked in read(), from the chunk lengths alone;
 * - a file pays for its chunks in bytes: after the first 1024 chunks, one more chunk for each KiB of file so far
 *   (800 000 empty chunks were walked one by one before). Checked in read();
 * - the pixel data is ONE zlib stream that inflates to exactly the rows the header declares and ends there:
 *   not a byte more inside the stream, not a byte after it, and not a row less (checkPixelStream(), which
 *   ImageReencoder calls after the size checks, so that it never inflates more than an allowed picture).
 *
 * @internal used only by ImageReencoder
 */
final class PngStructure
{
    private const string SIGNATURE = "\x89PNG\r\n\x1A\n";

    /** Colour type => the bit depths PNG allows for it. 0 grey, 2 colour, 3 palette, 4 grey + alpha, 6 colour + alpha. */
    private const array DEPTHS = [0 => [1, 2, 4, 8, 16], 2 => [8, 16], 3 => [1, 2, 4, 8], 4 => [8, 16], 6 => [8, 16]];

    private const int PALETTE = 3;

    /** Colour type => samples a pixel. */
    private const array CHANNELS = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4];

    /** Adam7: an interlaced picture is sent as seven smaller ones, each [first column, first row, column step, row step]. */
    private const array PASSES = [[0, 0, 8, 8], [4, 0, 8, 8], [0, 4, 4, 8], [2, 0, 4, 4], [0, 2, 2, 4], [1, 0, 2, 2], [0, 1, 1, 2]];

    /**
     * The most bytes the rows of any picture under the pixel ceiling can be: 8 bytes a pixel (colour and alpha at
     * 16 bits) and one filter byte a row. Stands in for the rows of a picture above the ceiling, which
     * ImageReencoder refuses for its size before anything is inflated or decoded.
     */
    private const int MOST_PIXEL_BYTES = 9 * ImageReencoder::MAX_DECODE_PIXELS;

    /** Chunks a file may have whatever its size; beyond them, one more for each KiB of file so far. */
    private const int FREE_CHUNKS = 1024;

    /**
     * How much pixel data is inflated in one step. Deflate packs at most about 1030 to 1, so one step gives at most
     * 2 MB: the check never holds more than that, whatever the file claims.
     */
    private const int INFLATE_STEP = 2048;

    /** A kept chunk is checksummed and copied in pieces of this size, so its data is never held a second time. */
    private const int COPY_STEP = 1 << 20;

    /** @throws FileRefused reason `image_unreadable` */
    public static function read(string $png): ImageShape
    {
        if (! str_starts_with($png, self::SIGNATURE)) {
            throw FileRefused::imageUnreadable();
        }

        $size = strlen($png);
        $clean = self::SIGNATURE;
        $header = null;
        $palette = false;
        $transparency = false;
        $pixels = 'before';   // before, inside, after the run of IDAT chunks
        $pixelData = 0;       // bytes of IDAT data so far
        $chunks = 0;
        $at = 8;
        while ($at + 12 <= $size) {
            $length = (ord($png[$at]) << 24) | (ord($png[$at + 1]) << 16) | (ord($png[$at + 2]) << 8) | ord($png[$at + 3]);
            $type = substr($png, $at + 4, 4);
            if ($length > $size - $at - 12 || preg_match('/\A[A-Za-z]{4}\z/', $type) !== 1) {
                break;
            }
            // A file made of thousands of empty or tiny chunks: refused at the first one too many.
            if (++$chunks > self::FREE_CHUNKS + intdiv($at, 1024)) {
                break;
            }
            // More pixel data than the rows can need: refused from the length, before the chunk is read.
            if ($type === 'IDAT' && $header !== null) {
                $pixelData += $length;
                if ($pixelData > $header['rows'] + intdiv($header['rows'], 4) + 1024) {
                    break;
                }
            }
            if ($pixels === 'inside' && $type !== 'IDAT') {
                $pixels = 'after';
            }

            $keep = false;
            if ($header === null) {
                if ($type !== 'IHDR') {
                    break;
                }
                // One byte more than a header has, so that a longer one is seen for what it is.
                $header = self::header(substr($png, $at + 8, min($length, 14)));
                $keep = true;
            } elseif ($type === 'IHDR') {
                break;
            } elseif ($type === 'PLTE') {
                $colours = intdiv($length, 3);
                if ($palette || $transparency || $pixels !== 'before' || $length % 3 !== 0 || $colours < 1 || $colours > 256 || in_array($header['colour'], [0, 4], true)) {
                    break;
                }
                $palette = true;
                // A true-colour picture may carry a suggested palette; the decoder does not need it.
                $keep = $header['colour'] === self::PALETTE;
            } elseif ($type === 'tRNS') {
                if ($transparency || $pixels !== 'before') {
                    break;
                }
                $transparency = true;
                $fits = match ($header['colour']) {
                    0 => $length === 2 && self::keyFits(substr($png, $at + 8, 2), $header['depth']),
                    2 => $length === 6 && self::keyFits(substr($png, $at + 8, 6), $header['depth']),
                    self::PALETTE => $palette && $length >= 1 && $length <= 256,
                    default => null,   // a picture with an alpha channel has no use for it: left out
                };
                if ($fits === false) {
                    break;
                }
                $keep = $fits === true;
            } elseif ($type === 'IDAT') {
                if ($pixels === 'after' || ($header['colour'] === self::PALETTE && ! $palette)) {
                    break;
                }
                $pixels = 'inside';
                $keep = true;
            } elseif ($type === 'IEND') {
                if ($length !== 0 || $pixels === 'before') {
                    break;
                }
                $keep = true;
            } elseif ((ord($type[0]) & 0x20) === 0) {
                // An upper-case first letter marks a chunk the picture cannot be read without, and we do not know it.
                break;
            }

            if ($keep && ! self::keepChunk($png, $at, $length, $clean)) {
                break;
            }
            if ($type === 'IEND') {
                return new ImageShape($header['width'], $header['height'], $clean, pixelBytes: $header['rows']);
            }
            $at += 12 + $length;
        }

        throw FileRefused::imageUnreadable();
    }

    /**
     * The pixel data of a PNG that read() has passed (`$shape->decodable`) must be one zlib stream that inflates to
     * exactly the rows the header declares (`$shape->pixelBytes`), and end there. Inflated here once, a small step
     * at a time, and given up at the first byte too many: a picture followed by gigabytes of zeros in the same
     * stream costs what the picture costs. Call it after the size checks: the rows of a picture that is too large
     * are never inflated.
     *
     * Refused (`image_unreadable`): more data in the stream than the rows; data after the end of the stream, in the
     * same chunk or a later one; a stream that ends before the last row (the decoder would allocate the whole
     * picture first and fail then); a stream that is not zlib, is broken or asks for a dictionary.
     *
     * @throws FileRefused reason `image_unreadable`
     */
    public static function checkPixelStream(ImageShape $shape): void
    {
        $png = $shape->decodable;
        $size = strlen($png);
        $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
        $left = $shape->pixelBytes;
        $given = 0;
        $ended = false;
        for ($at = 8; $inflate !== false && $at + 12 <= $size; $at += 12 + $length) {
            $length = (ord($png[$at]) << 24) | (ord($png[$at + 1]) << 16) | (ord($png[$at + 2]) << 8) | ord($png[$at + 3]);
            if (substr($png, $at + 4, 4) !== 'IDAT') {
                continue;
            }
            for ($from = $at + 8, $end = $from + $length; $from < $end; $from += self::INFLATE_STEP) {
                $step = substr($png, $from, min(self::INFLATE_STEP, $end - $from));
                $rows = $ended ? false : @inflate_add($inflate, $step, ZLIB_SYNC_FLUSH);
                if ($rows === false || strlen($rows) > $left) {
                    throw FileRefused::imageUnreadable();
                }
                $left -= strlen($rows);
                $given += strlen($step);
                $ended = inflate_get_status($inflate) === ZLIB_STREAM_END;
                // The stream is over: every byte given to it must have been part of it.
                if ($ended && inflate_get_read_len($inflate) !== $given) {
                    throw FileRefused::imageUnreadable();
                }
            }
        }
        if (! $ended || $left !== 0) {
            throw FileRefused::imageUnreadable();
        }
    }

    /**
     * Appends the chunk at $at (its length, type, data and checksum) to $clean and says whether its checksum is
     * right. The data is read a piece at a time: a pixel chunk can be the whole file, and taking it out as one
     * string, and again with its type in front for the checksum, held the file three times (independent
     * verification, finding B-2).
     */
    private static function keepChunk(string $png, int $at, int $length, string &$clean): bool
    {
        $checksum = hash_init('crc32b');
        $clean .= substr($png, $at, 4);
        // The checksum covers the type and the data.
        for ($from = $at + 4, $end = $at + 8 + $length; $from < $end; $from += self::COPY_STEP) {
            $piece = substr($png, $from, min(self::COPY_STEP, $end - $from));
            hash_update($checksum, $piece);
            $clean .= $piece;
        }
        $stored = substr($png, $at + 8 + $length, 4);
        $clean .= $stored;

        return hash_final($checksum, true) === $stored;
    }

    /**
     * IHDR: width, height (4 bytes each), bit depth, colour type, compression, filter, interlace (1 byte each).
     * `rows` is what the pixel stream must inflate to: every row with its filter byte in front.
     *
     * @return array{width: int<1, max>, height: int<1, max>, colour: int, depth: int, rows: int}
     */
    private static function header(string $data): array
    {
        $fields = strlen($data) === 13 ? unpack('Nwidth/Nheight/Cdepth/Ccolour/Ccompression/Cfilter/Cinterlace', $data) : false;
        if ($fields === false) {
            throw FileRefused::imageUnreadable();
        }
        $width = (int) $fields['width'];
        $height = (int) $fields['height'];
        $colour = (int) $fields['colour'];
        if ($width < 1 || $width > 0x7FFFFFFF || $height < 1 || $height > 0x7FFFFFFF
            || ! in_array((int) $fields['depth'], self::DEPTHS[$colour] ?? [], true)
            || $fields['compression'] !== 0 || $fields['filter'] !== 0 || ! in_array($fields['interlace'], [0, 1], true)) {
            throw FileRefused::imageUnreadable();
        }

        return [
            'width' => $width,
            'height' => $height,
            'colour' => $colour,
            'depth' => (int) $fields['depth'],
            'rows' => self::rowBytes($width, $height, self::CHANNELS[$colour] * (int) $fields['depth'], $fields['interlace'] === 1),
        ];
    }

    /**
     * Does GD see the same pixels as see-through as everybody else? The key is one 16-bit number a sample. Of a 16-bit picture
     * GD compares the upper half only, and hides pixels a person sees. A key above the depth of the picture it takes as it is,
     * where other readers look at its low bits: it shows pixels nobody sees. Both are rare, and a refused picture can be saved again.
     */
    private static function keyFits(string $key, int $depth): bool
    {
        $above = array_filter((array) unpack('n*', $key), fn (int $sample): bool => $sample >= 1 << $depth);

        return $depth < 16 && $above === [];
    }

    /**
     * The bytes of all rows of a picture before compression: one filter byte and the pixels of the row, packed to
     * whole bytes. An interlaced picture is the same sum over its seven passes (a pass with no column has no rows).
     */
    private static function rowBytes(int $width, int $height, int $bitsPerPixel, bool $interlaced): int
    {
        if ($width * $height > ImageReencoder::MAX_DECODE_PIXELS) {
            return self::MOST_PIXEL_BYTES;
        }

        $bytes = 0;
        foreach ($interlaced ? self::PASSES : [[0, 0, 1, 1]] as [$column, $row, $columnStep, $rowStep]) {
            $columns = intdiv($width - $column + $columnStep - 1, $columnStep);
            $rows = intdiv($height - $row + $rowStep - 1, $rowStep);
            if ($columns > 0 && $rows > 0) {
                $bytes += $rows * (1 + intdiv($columns * $bitsPerPixel + 7, 8));
            }
        }

        return $bytes;
    }
}
