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
 * 4. A PNG's pixel data is inflated once and must be exactly the declared rows (PngStructure::checkPixelStream).
 * 5. Only then GD decodes: a JPEG up to its end marker, a PNG with only the chunks a picture needs. The picture is drawn on a
 *    new canvas (scaled down to the cap when the caller allows it), turned upright from the EXIF orientation (GD
 *    ignores it, so a portrait phone photo would lie on its side), and written again. The new file is then cut
 *    down to the parts a picture needs: no EXIF, GPS, text chunk, comment, colour profile or byte after the image
 *    end survives. PNG transparency is kept, unless the caller asks for the picture on white
 *    (ImageLimits::$onWhite).
 *
 * Refusals are FileRefused with reason `type`, `image_too_small`, `image_too_large` or `image_unreadable`.
 *
 * Memory: one re-encode never plans to use more than MAX_WORKING_BYTES (256 MiB) on top of the upload it was
 * handed: its own copy of the file (what the decoder reads from), what GD takes for the pixels, the new file
 * while it is written, all inside PHP's memory_limit, and what libjpeg takes outside it. It works that out from
 * the header and the file size before it starts, and refuses (`image_too_large`) what does not fit the budget or
 * the memory this request has left; running out is a fatal error no code can catch. A server that runs N PHP
 * workers must be able to hold N x (256 MiB and the largest upload) of re-encodes at once, or let fewer requests
 * re-encode at a time (see Core/README.md).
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
     * What one re-encode may plan to use in all, on top of the upload it was handed: 256 MiB, inside PHP's
     * memory_limit (the class's own copy of the file, GD's pixels, the new file while it is written) and outside
     * it (libjpeg's coefficients) together. It is what the heaviest allowed picture needs, a 4096 x 4096
     * progressive JPEG without chroma subsampling and with nothing after its end marker: 5 + 4 + 6.75 bytes a
     * pixel and 4 MiB to spare. A 25 megapixel baseline JPEG plans for about 190 MiB, a 12 megapixel phone photo
     * for about 110 MiB. For a PNG the size of the file counts as well (the decoder reads from a copy of it):
     * 13 bytes a pixel, the file and 4 MiB, so a 4096 x 4096 PNG fits up to 44 MiB of file, a 12 megapixel one up
     * to 100 MiB. Size the server on this number: PHP workers x (256 MiB and the largest upload) is the most all
     * re-encodes can hold at one moment.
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
     * Public: ImageVariants counts a decode by the same numbers.
     */
    public const array DECODE_BYTES_PER_PIXEL = ['image/jpeg' => 5, 'image/png' => 9];

    public const int SPARE_BYTES = 4 * 1024 * 1024;

    /** GD's file reaches PixelsOnly in pieces of about this size, so it never stands in an output buffer whole. */
    private const int WRITE_PIECE = 65536;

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

        // The structure readers make the class's own copy of the file (what the decoder is given). Even that copy
        // is asked for first: running out of memory is a fatal error no code can catch. Twice the file, because
        // the copy grows piece by piece and PHP may move a growing string to a larger block, holding both.
        if (! $this->roomFor(2 * strlen($bytes) + self::SPARE_BYTES)) {
            throw FileRefused::imageTooLarge($limits->maxSide);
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
        // A JPEG with nothing after its end marker is given to the decoder as it came: no copy was made.
        $copyBytes = strlen($shape->decodable) === strlen($bytes) && $type === 'image/jpeg' ? 0 : strlen($shape->decodable);
        if ($width * $height > $ceiling || ! $this->fitsInMemory($type, $width * $height, $newWidth, $newHeight, $shape->nativeBytes, $copyBytes)) {
            throw FileRefused::imageTooLarge($limits->maxSide);
        }

        // A PNG's pixel data must be exactly the picture: one stream, the declared rows, nothing behind them. Only
        // now, after the size checks, so that no more is ever inflated than an allowed picture.
        if ($type === 'image/png') {
            PngStructure::checkPixelStream($shape);
        }

        // The orientation lives in the metadata that is about to go. JpegStructure read that one number itself;
        // the upload is never given to PHP's exif extension.
        $orientation = $shape->orientation;

        $source = $this->decode($shape->decodable);
        // The decoder is done with the class's copy of the file: it goes before the new file is written.
        unset($shape);
        // Whatever was read above, the decoder has the last word: its picture must have the size that was checked.
        if (imagesx($source) !== $width || imagesy($source) !== $height) {
            throw FileRefused::imageUnreadable();
        }
        $alpha = $type === 'image/png' && ! $limits->onWhite;
        // GD forgets the colour key of a true-colour PNG when it scales, and the colour nobody saw is there again. At its own
        // size it honours the key: so a PNG is first redrawn as large as it is, with real alpha or on white, then scaled.
        if ($type === 'image/png' && [$newWidth, $newHeight] !== [$width, $height]) {
            $source = $this->redraw($source, $width, $height, $alpha);
        }
        $canvas = $this->redraw($source, $newWidth, $newHeight, $alpha);
        unset($source);
        $canvas = $this->upright($canvas, $orientation);

        return new ReencodedImage(
            $this->encode($canvas, $type),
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
     * Would the whole re-encode fit? Counted from the header numbers and the file size, before anything more is
     * allocated.
     *
     * Inside PHP's memory_limit: $copyBytes, the class's own copy of the file that the decoder reads from, and on
     * top of it the heaviest of five moments: that copy while it is made; the decoded source next to the new
     * canvas; a decoded PNG next to itself redrawn at its own size, before it is scaled (4 bytes a pixel each); the
     * canvas next to its turned copy (4 bytes a pixel each); the canvas next to the new file while GD
     * writes it. A string that grows may be moved to a larger block and is for that moment held twice: so the
     * copy counts twice while it is made, and the new file is counted at the largest it can be, twice. Plus 4 MiB
     * to spare. A 12 megapixel photo needs about 110 MiB. GD allocates
     * through PHP, so running out is a fatal error no code can catch; this check refuses first.
     *
     * $nativeBytes is what the decoder holds in its own memory on top (JpegStructure). PHP's memory_limit does not
     * see it, so it is held against the working budget: inside and outside together never pass MAX_WORKING_BYTES,
     * however much memory PHP has left.
     */
    private function fitsInMemory(string $type, int $sourcePixels, int $newWidth, int $newHeight, int $nativeBytes, int $copyBytes): bool
    {
        $newPixels = $newWidth * $newHeight;
        $insidePhp = $copyBytes + max(
            $copyBytes,
            $sourcePixels * self::DECODE_BYTES_PER_PIXEL[$type] + $newPixels * 4,
            $type === 'image/png' ? $sourcePixels * 8 : 0,
            $newPixels * 8,
            $newPixels * 4 + 2 * $this->largestFile($type, $newWidth, $newHeight),
        ) + self::SPARE_BYTES;
        if ($insidePhp + $nativeBytes > self::MAX_WORKING_BYTES) {
            return false;
        }

        // The copy is held already: it is part of what this request uses now.
        return $this->roomFor($insidePhp - $copyBytes);
    }

    /**
     * The largest file GD can write for a picture of this size. PNG: every row with its filter byte, as it is
     * when nothing compresses (noise), and one part in 128 for block and chunk headers. JPEG at quality 85: 2 bytes
     * a pixel (noise, the densest picture there is, was measured at 0.76). 64 KiB for headers and tables.
     */
    private function largestFile(string $type, int $width, int $height): int
    {
        $bytes = $type === 'image/png' ? intdiv($height * (1 + 4 * $width) * 129, 128) : 2 * $width * $height;

        return $bytes + 65536;
    }

    /** Does this request have $bytes of memory left under PHP's memory_limit? */
    private function roomFor(int $bytes): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit <= 0 || $bytes <= $limit - memory_get_usage(true);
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
     * of a PNG, palette or true colour, comes through unchanged. Without it the canvas is white and the picture is
     * laid on it: what a colour under a fully see-through pixel was cannot be told any more.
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
        } else {
            imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($canvas, 255, 255, 255));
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

    /**
     * Writes the picture again and keeps only what a picture needs (PixelsOnly). GD writes into an output buffer
     * that hands every 64 KiB on to PixelsOnly, so the new file is held once, not once in the buffer, once as a
     * string and once more while it is cut down.
     */
    private function encode(GdImage $image, string $type): string
    {
        $kept = new PixelsOnly($type);
        ob_start($kept->take(...), self::WRITE_PIECE);
        try {
            $written = $type === 'image/png' ? imagepng($image) : imagejpeg($image, null, self::JPEG_QUALITY);
        } finally {
            // Hands the last piece to PixelsOnly; nothing of the file reaches the real output.
            ob_end_clean();
        }
        $bytes = $kept->bytes();
        if (! $written || $bytes === null || $bytes === '') {
            throw FileRefused::imageUnreadable();
        }

        return $bytes;
    }
}
