<?php

declare(strict_types=1);

namespace App\Core\Files;

use GdImage;
use InvalidArgumentException;
use Throwable;

/**
 * Small WebP copies of a picture ImageReencoder wrote (shared base of WP-10 and WP-11; plan-WP-10 decision 31 and
 * "Shared base" item 4). A page then sends a phone the small copy, never the 1 to 3 MB original (FR-WEB-06).
 *
 *   $image = $reencoder->reencode($upload->getContent(), new ImageLimits(downscale: true));
 *   foreach ($variants->make($image, $widths, $maxBytes) as $copy) {
 *       $files->storeGenerated($path($copy->width), $copy->bytes, ImageVariants::MIME);
 *   }
 *
 * - One copy per asked width that is not wider than the picture, smallest first, the height kept in proportion.
 *   A width asked twice gives one copy. No copy is ever scaled up.
 * - Quality 80. With $maxBytes a copy that is larger is written again at 60, then at 40; a width that still cannot
 *   meet the size is left out (the caller shows the alt text instead, plan-WP-10 decision 32).
 * - WebP only, with no JPEG fallback: every browser the product supports reads it, and a build whose PHP cannot
 *   write it must fail its tests (ImageVariantsTest), never serve quiet JPEG copies.
 * - It stores nothing and holds no width list: the caller passes the widths (a setting) and chooses the keys.
 *
 * Memory: the same rule as ImageReencoder. Before anything is decoded, and again before each copy, the cost is
 * worked out from the sizes and held against the memory this request has left and against
 * ImageReencoder::MAX_WORKING_BYTES. What does not fit is LEFT OUT (no copy of that width, or no copy at all),
 * never tried: running out of memory is a fatal error no code can catch, and an upload must not die for a copy.
 * Counted inside PHP's memory_limit: the decoded picture (5 bytes a pixel for a JPEG, 9 for a PNG), and for the
 * copy being made its canvas (4 bytes a pixel), the pixels GD hands to the WebP encoder (4 more; measured 4.7 with
 * the file) and the new file twice (in the output buffer and as the string). Counted against the working budget
 * only: what the WebP encoder holds in its own memory (20 bytes a pixel of the copy, 40 for a PNG). So a copy as
 * wide as a very large original is left out: a 4000 x 3000 photo gets its 1600 copy, not a 4000 one.
 */
final class ImageVariants
{
    public const string MIME = 'image/webp';

    /** The qualities a copy is written at, in this order, until it meets the size asked for. */
    public const array QUALITIES = [80, 60, 40];

    /**
     * What the WebP encoder holds in its own memory for one pixel of the copy, outside PHP's memory_limit. Measured
     * on 2048 x 2048 noise with PHP 8.5 and its bundled GD (the high-water mark of the process around one
     * imagewebp() call, less what PHP itself took): 16.2 bytes a pixel for an opaque picture, 33.6 with noise in
     * the alpha channel (the alpha plane is written by the lossless coder). Counted with room to spare; a PNG is
     * always counted as if it had alpha.
     */
    private const array NATIVE_BYTES_PER_PIXEL = ['image/jpeg' => 20, 'image/png' => 40];

    /**
     * @param  list<int>  $widths  the widths asked for, in pixels (each at least 1)
     * @param  int|null  $maxBytes  the largest a copy may be, in bytes; null = quality 80 whatever the size
     * @return list<ImageVariant> smallest first; empty when no asked width fits the picture or the memory
     *
     * @throws InvalidArgumentException a width or size below 1, a type ImageReencoder does not write, or bytes
     *                                  that are not the picture the object says (a mistake in the caller)
     */
    public function make(ReencodedImage $image, array $widths, ?int $maxBytes = null): array
    {
        if ($maxBytes !== null && $maxBytes < 1) {
            throw new InvalidArgumentException("ImageVariants: maxBytes must be at least 1, got {$maxBytes}.");
        }
        foreach ($widths as $width) {
            if ($width < 1) {
                throw new InvalidArgumentException("ImageVariants: a width must be at least 1 pixel, got {$width}.");
            }
        }
        if (! in_array($image->mime, ImageLimits::TYPES, true)) {
            throw new InvalidArgumentException("ImageVariants: {$image->mime} is not a type ImageReencoder writes.");
        }
        $this->assertIsThePicture($image);

        $widths = array_values(array_unique(array_filter($widths, fn (int $width): bool => $width <= $image->width)));
        sort($widths);
        if ($widths === []) {
            return [];
        }

        // The decoded picture stays in memory while every copy is made: it must fit before anything else.
        $sourceBytes = $image->width * $image->height * ImageReencoder::DECODE_BYTES_PER_PIXEL[$image->mime];
        if ($image->width * $image->height > ImageReencoder::MAX_DECODE_PIXELS
            || $sourceBytes + ImageReencoder::SPARE_BYTES > ImageReencoder::MAX_WORKING_BYTES
            || ! $this->roomFor($sourceBytes + ImageReencoder::SPARE_BYTES)) {
            return [];
        }
        $source = $this->decode($image);
        if ($source === null) {
            return [];
        }

        $copies = [];
        foreach ($widths as $width) {
            $height = max(1, intdiv($image->height * $width + intdiv($image->width, 2), $image->width));
            $pixels = $width * $height;
            $insidePhp = $pixels * 8 + 2 * self::largestFile($width, $height);
            $native = $pixels * self::NATIVE_BYTES_PER_PIXEL[$image->mime];
            if ($sourceBytes + $insidePhp + $native + ImageReencoder::SPARE_BYTES > ImageReencoder::MAX_WORKING_BYTES
                || ! $this->roomFor($insidePhp + ImageReencoder::SPARE_BYTES)) {
                continue;
            }

            $copy = $this->copy($source, $width, $height, alpha: $image->mime === 'image/png', maxBytes: $maxBytes);
            if ($copy !== null) {
                $copies[] = $copy;
            }
        }

        return $copies;
    }

    /**
     * The header of the bytes (no pixel is read) must say the type and the size the object says: every count
     * below trusts those numbers.
     */
    private function assertIsThePicture(ReencodedImage $image): void
    {
        $info = @getimagesizefromstring($image->bytes);
        $type = $image->mime === 'image/png' ? IMAGETYPE_PNG : IMAGETYPE_JPEG;
        if ($info === false || $info[2] !== $type) {
            throw new InvalidArgumentException("ImageVariants: the bytes are not the {$image->mime} picture the object says.");
        }
        if ($info[0] !== $image->width || $info[1] !== $image->height || $info[0] < 1 || $info[1] < 1) {
            throw new InvalidArgumentException("ImageVariants: the bytes are {$info[0]} x {$info[1]}, not the size the object says ({$image->width} x {$image->height}).");
        }
    }

    private function decode(ReencodedImage $image): ?GdImage
    {
        try {
            $source = @imagecreatefromstring($image->bytes);
        } catch (Throwable) {
            return null;
        }
        // Whatever the header said, the decoder has the last word: its picture must have the size that was counted.
        if (! $source instanceof GdImage || imagesx($source) !== $image->width || imagesy($source) !== $image->height) {
            return null;
        }

        return $source;
    }

    /**
     * One copy: the picture drawn on a new canvas of the asked size (alpha stored as it is, never blended, so the
     * transparency of a PNG comes through), written as WebP at the first quality that meets $maxBytes.
     *
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    private function copy(GdImage $source, int $width, int $height, bool $alpha, ?int $maxBytes): ?ImageVariant
    {
        $canvas = imagecreatetruecolor($width, $height);
        if (! $canvas instanceof GdImage) {
            return null;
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

        foreach (self::QUALITIES as $quality) {
            $bytes = $this->encode($canvas, $quality);
            if ($bytes === null) {
                return null;
            }
            if ($maxBytes === null || strlen($bytes) <= $maxBytes) {
                return new ImageVariant($bytes, $width, $height, $quality);
            }
            unset($bytes);
        }

        return null;
    }

    private function encode(GdImage $canvas, int $quality): ?string
    {
        ob_start();
        try {
            $written = imagewebp($canvas, null, $quality);
        } catch (Throwable) {
            $written = false;
        } finally {
            $bytes = (string) ob_get_clean();
        }

        return $written && $bytes !== '' ? $bytes : null;
    }

    /**
     * The largest WebP file GD can write for a copy of this size: 3 bytes a pixel and 64 KiB for headers. Noise
     * with noise in its alpha, the densest picture there is, was measured at 1.58 bytes a pixel at quality 80
     * (0.69 without alpha).
     */
    private static function largestFile(int $width, int $height): int
    {
        return 3 * $width * $height + 65536;
    }

    /** Does this request have $bytes of memory left under PHP's memory_limit? */
    private function roomFor(int $bytes): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit <= 0 || $bytes <= $limit - memory_get_usage(true);
    }
}
