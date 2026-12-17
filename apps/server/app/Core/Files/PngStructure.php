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
 * that are double, after the pixel data or of the wrong length; pixel data that is missing or in two places; no
 * IEND, or an IEND with data. Other ancillary chunks (text, time, gamma, colour profile, EXIF, animation frames)
 * are simply left out.
 *
 * @internal used only by ImageReencoder
 */
final class PngStructure
{
    private const string SIGNATURE = "\x89PNG\r\n\x1A\n";

    /** Colour type => the bit depths PNG allows for it. 0 grey, 2 colour, 3 palette, 4 grey + alpha, 6 colour + alpha. */
    private const array DEPTHS = [0 => [1, 2, 4, 8, 16], 2 => [8, 16], 3 => [1, 2, 4, 8], 4 => [8, 16], 6 => [8, 16]];

    private const int PALETTE = 3;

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
        $at = 8;
        while ($at + 12 <= $size) {
            $length = (ord($png[$at]) << 24) | (ord($png[$at + 1]) << 16) | (ord($png[$at + 2]) << 8) | ord($png[$at + 3]);
            $type = substr($png, $at + 4, 4);
            if ($length > $size - $at - 12 || preg_match('/\A[A-Za-z]{4}\z/', $type) !== 1) {
                break;
            }
            $data = substr($png, $at + 8, $length);
            if ($pixels === 'inside' && $type !== 'IDAT') {
                $pixels = 'after';
            }

            $keep = false;
            if ($header === null) {
                if ($type !== 'IHDR') {
                    break;
                }
                $header = self::header($data);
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
                    0 => $length === 2,
                    2 => $length === 6,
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

            if ($keep) {
                if (substr($png, $at + 8 + $length, 4) !== pack('N', crc32($type.$data))) {
                    break;
                }
                $clean .= substr($png, $at, 12 + $length);
            }
            if ($type === 'IEND') {
                return new ImageShape($header['width'], $header['height'], $clean);
            }
            $at += 12 + $length;
        }

        throw FileRefused::imageUnreadable();
    }

    /**
     * IHDR: width, height (4 bytes each), bit depth, colour type, compression, filter, interlace (1 byte each).
     *
     * @return array{width: int<1, max>, height: int<1, max>, colour: int}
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

        return ['width' => $width, 'height' => $height, 'colour' => $colour];
    }
}
