<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Reads the start of a JPEG the way libjpeg will, and refuses anything two readers could read two ways
 * (security review of the shared base, finding 1).
 *
 * Why: PHP's getimagesize and libjpeg (inside GD) do not walk a JPEG alike. A marker with no length (TEM, RSTn)
 * is skipped by libjpeg, while PHP takes the next two bytes for a length and jumps. A file built on that showed
 * PHP 64 x 64 and made GD allocate 6000 x 6000. So the size that is checked must be the size libjpeg will use:
 * - every segment starts exactly where the one before ended (no gap, no fill byte);
 * - before the scan only what a photo needs: APP0 to APP15, COM, DQT, DHT, DRI and ONE frame header
 *   (SOF0 baseline, SOF1 extended, SOF2 progressive); anything else is refused: TEM, RSTn, a second SOI, EOI,
 *   DNL, DHP, EXP, arithmetic and lossless frames, reserved markers;
 * - the frame header is 8 bit, has a width and a height, 1, 3 or 4 components with sampling factors 1 to 4;
 * - the first scan header follows the frame and names 1 to "all" components.
 * From there on libjpeg cannot change the size: a second frame header after the first scan is its own error.
 *
 * The frame also tells what libjpeg will hold in its own memory, outside PHP's memory_limit (finding 2): for a
 * progressive JPEG, or one whose first scan does not carry every component, the DCT coefficients of the whole
 * picture, 2 bytes a sample (6 bytes a pixel without chroma subsampling, 3 with the usual 4:2:0).
 *
 * @internal used only by ImageReencoder
 */
final class JpegStructure
{
    private const int SOS = 0xDA;

    /** Baseline, extended sequential, progressive: the Huffman-coded frames libjpeg decodes. */
    private const array FRAMES = [0xC0, 0xC1, 0xC2];

    private const int PROGRESSIVE = 0xC2;

    /** DQT, DHT, DRI, COM: the other segments allowed before the scan (APP0 to APP15 are a range). */
    private const array TABLES = [0xDB, 0xC4, 0xDD, 0xFE];

    /** @throws FileRefused reason `image_unreadable` */
    public static function read(string $jpeg): ImageShape
    {
        $size = strlen($jpeg);
        if (! str_starts_with($jpeg, "\xFF\xD8")) {
            throw FileRefused::imageUnreadable();
        }

        $frame = null;
        $at = 2;
        while ($at + 4 <= $size && $jpeg[$at] === "\xFF") {
            $marker = ord($jpeg[$at + 1]);
            $length = (ord($jpeg[$at + 2]) << 8) | ord($jpeg[$at + 3]);
            if ($length < 2 || $at + 2 + $length > $size) {
                break;
            }
            $payload = substr($jpeg, $at + 4, $length - 2);

            if ($marker === self::SOS) {
                if ($frame === null) {
                    break;
                }

                return self::shape($jpeg, $frame, $payload);
            }
            if (in_array($marker, self::FRAMES, true)) {
                if ($frame !== null) {
                    break;
                }
                $frame = self::frame($marker, $payload);
            } elseif (! ($marker >= 0xE0 && $marker <= 0xEF) && ! in_array($marker, self::TABLES, true)) {
                break;
            }
            $at += 2 + $length;
        }

        throw FileRefused::imageUnreadable();
    }

    /**
     * The frame header: sample size, height, width, then id, sampling and table of each component.
     *
     * @return array{progressive: bool, width: int<1, max>, height: int<1, max>, sampling: non-empty-list<array{0: int<1, 4>, 1: int<1, 4>}>}
     */
    private static function frame(int $marker, string $payload): array
    {
        $components = strlen($payload) >= 6 ? ord($payload[5]) : 0;
        if (! in_array($components, [1, 3, 4], true) || strlen($payload) !== 6 + 3 * $components || ord($payload[0]) !== 8) {
            throw FileRefused::imageUnreadable();
        }
        $height = (ord($payload[1]) << 8) | ord($payload[2]);
        $width = (ord($payload[3]) << 8) | ord($payload[4]);
        if ($width < 1 || $height < 1) {
            throw FileRefused::imageUnreadable();
        }

        $sampling = [];
        for ($i = 0; $i < $components; $i++) {
            $factors = ord($payload[6 + 3 * $i + 1]);
            $horizontal = $factors >> 4;
            $vertical = $factors & 0x0F;
            if ($horizontal < 1 || $horizontal > 4 || $vertical < 1 || $vertical > 4 || ord($payload[6 + 3 * $i + 2]) > 3) {
                throw FileRefused::imageUnreadable();
            }
            $sampling[] = [$horizontal, $vertical];
        }

        return ['progressive' => $marker === self::PROGRESSIVE, 'width' => $width, 'height' => $height, 'sampling' => $sampling];
    }

    /**
     * @param  array{progressive: bool, width: int<1, max>, height: int<1, max>, sampling: non-empty-list<array{0: int<1, 4>, 1: int<1, 4>}>}  $frame
     * @param  string  $scan  the payload of the first scan header: component count, 2 bytes a component, 3 more
     */
    private static function shape(string $jpeg, array $frame, string $scan): ImageShape
    {
        $components = count($frame['sampling']);
        $inScan = $scan === '' ? 0 : ord($scan[0]);
        if ($inScan < 1 || $inScan > $components || strlen($scan) !== 4 + 2 * $inScan) {
            throw FileRefused::imageUnreadable();
        }
        // libjpeg decides this at the first scan, the same way: has_multiple_scans.
        $multiScan = $frame['progressive'] || $inScan < $components;

        return new ImageShape(
            $frame['width'],
            $frame['height'],
            $jpeg,
            $components,
            $multiScan,
            $multiScan ? self::coefficientBytes($frame['width'], $frame['height'], $frame['sampling']) : 0,
        );
    }

    /**
     * What libjpeg holds for a multi-scan JPEG: every component's coefficients, 2 bytes each, on a grid rounded up
     * to whole MCUs; one eighth on top for its other buffers (measured: 3.09 bytes a pixel at 4:2:0, 3 by this sum).
     *
     * @param  non-empty-list<array{0: int<1, 4>, 1: int<1, 4>}>  $sampling
     */
    private static function coefficientBytes(int $width, int $height, array $sampling): int
    {
        $maxHorizontal = max(array_column($sampling, 0));
        $maxVertical = max(array_column($sampling, 1));
        $mcuColumns = intdiv($width + 8 * $maxHorizontal - 1, 8 * $maxHorizontal);
        $mcuRows = intdiv($height + 8 * $maxVertical - 1, 8 * $maxVertical);

        $samples = 0;
        foreach ($sampling as [$horizontal, $vertical]) {
            $samples += ($mcuColumns * $horizontal * 8) * ($mcuRows * $vertical * 8);
        }

        return intdiv($samples * 2 * 9, 8);
    }
}
