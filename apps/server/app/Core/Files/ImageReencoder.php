<?php

declare(strict_types=1);

namespace App\Core\Files;

use GdImage;
use Throwable;

/**
 * Decodes an uploaded JPEG or PNG and writes it again from its pixels only (shared base of WP-08 and WP-09;
 * plan-WP-09 "Shared base" piece 2 and review R20; spec/03 8.5). Used for logos, CMS images and identity evidence:
 * what is stored is a picture this server made, never the bytes a stranger sent.
 *
 *   $image = $reencoder->reencode($upload->getContent(), new ImageLimits(downscale: true));
 *   $files->storeGenerated($path, $image->bytes, $image->mime);
 *
 * The order is the protection:
 * 1. The real type comes from the first bytes (ContentType) and must be one the caller allows.
 * 2. The structure is read here, strictly, before any decoder sees the file (JpegStructure, PngStructure): the
 *    size that is checked is the size the decoder will allocate for, and a file two readers could read two ways
 *    is refused. PHP's own header read (getimagesizefromstring) must agree. A JPEG with four colour components
 *    (CMYK, a print file) is refused as a type: no caller needs it.
 * 3. Width and height are checked against the caller's limits, the pixel ceilings, the working budget and the
 *    memory left. A file that declares 30000 x 30000 is refused here, before a pixel is allocated. GD would
 *    otherwise ask for 4 bytes a pixel and the request would die.
 * 4. Only then GD decodes: a JPEG up to its end marker, a PNG with only the chunks a picture needs. The picture is drawn on a
 *    new canvas (scaled down to the cap when the caller allows it), turned upright from the EXIF orientation (GD
 *    ignores it, so a portrait phone photo would lie on its side), and written again. The new file is then cut
 *    down to the parts a picture needs: no EXIF, GPS, text chunk, comment, colour profile or byte after the image
 *    end survives. PNG transparency is kept.
 *
 * Refusals are FileRefused with reason `type`, `image_too_small`, `image_too_large` or `image_unreadable`.
 *
 * Memory: one re-encode never plans to use more than MAX_WORKING_BYTES (256 MiB), counting what GD takes inside
 * PHP's memory_limit and what libjpeg takes outside it. A server that runs N PHP workers must be able to hold
 * N x 256 MiB of re-encodes at once, or let fewer requests re-encode at a time (see Core/README.md).
 */
final class ImageReencoder
{
    /**
     * The cap on the long side of anything this class writes: 4096 px (at most 4096 x 4096, about 16.8 megapixels,
     * 64 MB as GD pixels). Fixed on the shared base; plan-WP-09 assumed the same number, nothing in the code base
     * asks for another (the largest caller limit is the logo's 2048).
     */
    public const int MAX_SIDE = 4096;

    /**
     * The most pixels this class will ever decode, to scale a large photo down: 6144 x 4096, about 25 megapixels
     * (a 24 megapixel camera photo of 6000 x 4000 fits; about 100 MB as GD pixels). Anything that declares more is
     * refused from the header, whatever the memory left.
     */
    public const int MAX_DECODE_PIXELS = 6144 * 4096;

    /**
     * The ceiling for a JPEG the decoder cannot decode row by row (progressive, or one scan per component): never
     * more pixels than the largest picture this class writes. libjpeg holds such a picture's coefficients whole,
     * up to 6.75 bytes a pixel as counted here, in its own memory, outside PHP's memory_limit. Cameras write
     * baseline JPEGs; a progressive one is a picture saved "for the web", which has no reason to be larger.
     */
    public const int MAX_MULTISCAN_PIXELS = self::MAX_SIDE * self::MAX_SIDE;

    /**
     * What one re-encode may plan to use in all: 256 MiB, inside PHP's memory_limit (GD's pixels) and outside it
     * (libjpeg's coefficients) together. It is what the heaviest allowed picture needs, a 4096 x 4096 progressive
     * JPEG without chroma subsampling: 5 + 4 + 6.75 bytes a pixel and 4 MiB to spare. A 25 megapixel baseline JPEG
     * plans for about 190 MiB, a 12 megapixel phone photo for about 110 MiB; a PNG fits up to 21 to 25 megapixels.
     * Size the server on this number: PHP workers x 256 MiB is the most all re-encodes can hold at one moment.
     */
    public const int MAX_WORKING_BYTES = 256 * 1024 * 1024;

    /**
     * The most scans a progressive (multi-scan) JPEG may have. libjpeg goes over the whole picture once for every
     * scan (measured: 0.85 ms of CPU for each scan and megapixel), and a scan can be 12 bytes, so a small file
     * with thousands of scans costs minutes. Real encoders write 10 (libjpeg's standard script, which GD and most
     * cameras' software use) to about 14 (optimised scripts): 32 leaves room and keeps the worst case, 32 scans of
     * MAX_MULTISCAN_PIXELS, at about half a second. A JPEG whose first scan carries every component has one scan.
     */
    public const int MAX_JPEG_SCANS = 32;

    private const int JPEG_QUALITY = 85;

    /** The PNG signature is 8 bytes, the JPEG one 3. */
    private const int SIGNATURE_BYTES = 8;

    /**
     * Inside PHP's memory_limit (GD allocates through PHP): GD keeps 4 bytes a pixel; while it reads a PNG it also
     * holds every raw row (up to 4 more). One spare each. Measured on 4000 x 3000: JPEG 3.9, PNG 6.8 bytes a pixel.
     */
    private const array DECODE_BYTES_PER_PIXEL = ['image/jpeg' => 5, 'image/png' => 9];

    private const int SPARE_BYTES = 4 * 1024 * 1024;

    /** The parts of a PNG a picture needs. Every other chunk (text, time, EXIF, colour profile, physical size) goes. */
    private const array PNG_CHUNKS = ['IHDR', 'PLTE', 'IDAT', 'IEND'];

    /**
     * @throws FileRefused reason `type`, `image_too_small`, `image_too_large` or `image_unreadable`
     */
    public function reencode(string $bytes, ImageLimits $limits): ReencodedImage
    {
        // The signature alone (8 bytes). FileStore refuses an upload that is also a PDF further in; here such a
        // file is read as the picture it starts as, and whatever else it carried is gone from what comes out.
        $type = ContentType::sniff(substr($bytes, 0, self::SIGNATURE_BYTES));
        if ($type === null || ! in_array($type, $limits->types, true)) {
            throw FileRefused::type($type, $limits->types);
        }

        // Read strictly, by our own rules, before any decoder: what the decoder will allocate for, and what it is given.
        $shape = $type === 'image/png' ? PngStructure::read($bytes) : JpegStructure::read($bytes);
        if ($shape->components === 4) {
            throw FileRefused::type('image/jpeg with four colour components (CMYK)', $limits->types);
        }
        // PHP's own header read, of the very bytes the decoder will get, must say the same size.
        [$width, $height] = $this->headerSize($shape->decodable, $type);
        if ($width !== $shape->width || $height !== $shape->height) {
            throw FileRefused::imageUnreadable();
        }

        // From the header only: nothing is decoded before every size check below has passed.
        if (min($width, $height) < $limits->minSide) {
            throw FileRefused::imageTooSmall($limits->minSide);
        }
        if (max($width, $height) > $limits->maxSide && ! $limits->downscale) {
            throw FileRefused::imageTooLarge($limits->maxSide);
        }
        [$newWidth, $newHeight] = $this->fit($width, $height, $limits->maxSide);
        $ceiling = $shape->multiScan ? self::MAX_MULTISCAN_PIXELS : self::MAX_DECODE_PIXELS;
        if ($width * $height > $ceiling || ! $this->fitsInMemory($type, $width * $height, $newWidth * $newHeight, $shape->nativeBytes)) {
            throw FileRefused::imageTooLarge($limits->maxSide);
        }

        // Read before the pixels are copied: the orientation lives in the metadata that is about to go.
        $orientation = $type === 'image/jpeg' ? $this->orientation($shape->decodable) : 1;

        $source = $this->decode($shape->decodable);
        // Whatever was read above, the decoder has the last word: its picture must have the size that was checked.
        if (imagesx($source) !== $width || imagesy($source) !== $height) {
            throw FileRefused::imageUnreadable();
        }
        $canvas = $this->redraw($source, $newWidth, $newHeight, alpha: $type === 'image/png');
        unset($source);
        $canvas = $this->upright($canvas, $orientation);

        return new ReencodedImage(
            $this->pixelsOnly($this->encode($canvas, $type), $type),
            $type,
            imagesx($canvas),
            imagesy($canvas),
        );
    }

    /**
     * Width and height as the file's header declares them. No pixel is read or allocated.
     *
     * @return array{0: int<1, max>, 1: int<1, max>}
     */
    private function headerSize(string $bytes, string $type): array
    {
        $info = @getimagesizefromstring($bytes);
        $expected = $type === 'image/png' ? IMAGETYPE_PNG : IMAGETYPE_JPEG;
        if ($info === false || $info[2] !== $expected || $info[0] < 1 || $info[1] < 1) {
            throw FileRefused::imageUnreadable();
        }

        return [max(1, $info[0]), max(1, $info[1])];
    }

    /**
     * The size after the long side is brought down to $maxSide (unchanged when it already fits). No side below 1.
     *
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     * @return array{0: int<1, max>, 1: int<1, max>}
     */
    private function fit(int $width, int $height, int $maxSide): array
    {
        $long = max($width, $height);
        if ($long <= $maxSide) {
            return [$width, $height];
        }

        return [
            max(1, intdiv($width * $maxSide + intdiv($long, 2), $long)),
            max(1, intdiv($height * $maxSide + intdiv($long, 2), $long)),
        ];
    }

    /**
     * Would decoding and redrawing fit? Counted from the header numbers, before anything is allocated.
     *
     * Inside PHP's memory_limit, for the two heaviest moments: the decoded source next to the new canvas, and (the
     * source freed) the canvas next to its turned copy, at 4 bytes a pixel, plus 4 MiB to spare. A 12 megapixel
     * photo needs about 110 MB. GD allocates through PHP, so running out is a fatal error no code can catch; this
     * check refuses first.
     *
     * $nativeBytes is what the decoder holds in its own memory on top (JpegStructure). PHP's memory_limit does not
     * see it, so it is held against the working budget: inside and outside together never pass MAX_WORKING_BYTES,
     * however much memory PHP has left.
     */
    private function fitsInMemory(string $type, int $sourcePixels, int $newPixels, int $nativeBytes): bool
    {
        $insidePhp = max($sourcePixels * self::DECODE_BYTES_PER_PIXEL[$type] + $newPixels * 4, $newPixels * 8) + self::SPARE_BYTES;
        if ($insidePhp + $nativeBytes > self::MAX_WORKING_BYTES) {
            return false;
        }
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit <= 0 || $insidePhp <= $limit - memory_get_usage(true);
    }

    /** The EXIF orientation of a JPEG, 1 to 8; 1 (upright) when there is none or it cannot be read. */
    private function orientation(string $bytes): int
    {
        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            return 1;
        }
        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $exif = @exif_read_data($stream);
        } catch (Throwable) {
            $exif = false;
        } finally {
            fclose($stream);
        }
        $orientation = is_array($exif) ? ($exif['Orientation'] ?? 1) : 1;

        return is_int($orientation) && $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    private function decode(string $bytes): GdImage
    {
        try {
            $image = @imagecreatefromstring($bytes);
        } catch (Throwable) {
            $image = false;
        }
        if (! $image instanceof GdImage) {
            throw FileRefused::imageUnreadable();
        }

        return $image;
    }

    /**
     * The picture on a canvas of our own, in true colour: copied pixel for pixel, or scaled when the size differs.
     * With $alpha the canvas starts fully clear and alpha is stored as it is (never blended), so the transparency
     * of a PNG, palette or true colour, comes through unchanged.
     *
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    private function redraw(GdImage $source, int $width, int $height, bool $alpha): GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);
        if (! $canvas instanceof GdImage) {
            throw FileRefused::imageUnreadable();
        }
        if ($alpha) {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        }
        if ($width === imagesx($source) && $height === imagesy($source)) {
            imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);
        } else {
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        }

        return $canvas;
    }

    /**
     * Turns the picture the way the camera meant it (EXIF orientation: where row 0 and column 0 of the stored
     * picture are seen). 1 top/left: as stored. 2 top/right: mirrored. 3 bottom/right: upside down. 4 bottom/left:
     * flipped. 5 left/top, 6 right/top, 7 right/bottom, 8 left/bottom: lying on a side (5 and 7 also mirrored).
     * imagerotate() turns counter-clockwise, so 270 is a quarter turn clockwise.
     */
    private function upright(GdImage $image, int $orientation): GdImage
    {
        $turns = [5 => 270, 6 => 270, 7 => 90, 8 => 90];
        if (isset($turns[$orientation])) {
            $turned = imagerotate($image, $turns[$orientation], 0);
            if (! $turned instanceof GdImage) {
                throw FileRefused::imageUnreadable();
            }
            $image = $turned;
        }
        $flip = match ($orientation) {
            2, 5, 7 => IMG_FLIP_HORIZONTAL,
            3 => IMG_FLIP_BOTH,
            4 => IMG_FLIP_VERTICAL,
            default => null,
        };
        if ($flip !== null) {
            imageflip($image, $flip);
        }

        return $image;
    }

    private function encode(GdImage $image, string $type): string
    {
        ob_start();
        try {
            $written = $type === 'image/png' ? imagepng($image) : imagejpeg($image, null, self::JPEG_QUALITY);
        } finally {
            $bytes = (string) ob_get_clean();
        }
        if (! $written || $bytes === '') {
            throw FileRefused::imageUnreadable();
        }

        return $bytes;
    }

    /**
     * The file GD wrote, cut down to what a picture needs. GD adds little (a comment naming itself in a JPEG, the
     * physical size in a PNG), but "nothing but pixels" should not depend on the GD version.
     */
    private function pixelsOnly(string $bytes, string $type): string
    {
        return $type === 'image/png' ? $this->pngPixelsOnly($bytes) : $this->jpegPixelsOnly($bytes);
    }

    /** Signature, then only the IHDR, PLTE, IDAT and IEND chunks; nothing after IEND. */
    private function pngPixelsOnly(string $png): string
    {
        $out = substr($png, 0, 8);
        $at = 8;
        $size = strlen($png);
        while ($at + 12 <= $size) {
            $length = unpack('N', substr($png, $at, 4));
            $length = is_array($length) && is_int($length[1]) ? $length[1] : -1;
            $chunkType = substr($png, $at + 4, 4);
            if ($length < 0 || $at + 12 + $length > $size) {
                break;
            }
            if (in_array($chunkType, self::PNG_CHUNKS, true)) {
                $out .= substr($png, $at, 12 + $length);
            }
            if ($chunkType === 'IEND') {
                return $out;
            }
            $at += 12 + $length;
        }

        throw FileRefused::imageUnreadable();
    }

    /**
     * Start of image, then every segment but the application blocks APP1 to APP15 (EXIF, XMP, colour profiles) and
     * comments; from the start of scan on, the coded picture as it is. The JFIF header (APP0) stays.
     */
    private function jpegPixelsOnly(string $jpeg): string
    {
        $out = substr($jpeg, 0, 2);
        $at = 2;
        $size = strlen($jpeg);
        while ($at + 4 <= $size && $jpeg[$at] === "\xFF") {
            $marker = ord($jpeg[$at + 1]);
            if ($marker === 0xDA) {
                return $out.substr($jpeg, $at);
            }
            $length = unpack('n', substr($jpeg, $at + 2, 2));
            $length = is_array($length) && is_int($length[1]) ? $length[1] : 0;
            if ($length < 2) {
                break;
            }
            if (! ($marker >= 0xE1 && $marker <= 0xEF) && $marker !== 0xFE) {
                $out .= substr($jpeg, $at, 2 + $length);
            }
            $at += 2 + $length;
        }

        throw FileRefused::imageUnreadable();
    }
}
