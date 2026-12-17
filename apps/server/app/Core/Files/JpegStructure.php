<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Walks a JPEG from its start marker to its end marker the way libjpeg will, and refuses anything two readers
 * could read two ways or that costs the decoder more than a picture should (security review of the shared base).
 *
 * Two readers, two sizes. PHP's getimagesize and libjpeg (inside GD) do not walk a JPEG alike. A marker with no
 * length (TEM, RSTn) is skipped by libjpeg, while PHP takes the next two bytes for a length and jumps. A file built
 * on that showed PHP 64 x 64 and made GD allocate 6000 x 6000. So the size that is checked must be the size libjpeg
 * will use:
 * - every segment starts exactly where the one before ended (no gap, no fill byte);
 * - before the first scan only what a photo needs: APP0 to APP15, COM, DQT, DHT, DRI and ONE frame header
 *   (SOF0 baseline, SOF1 extended, SOF2 progressive); anything else is refused: TEM, RSTn, a second SOI, EOI,
 *   DNL, DHP, EXP, arithmetic and lossless frames, reserved markers;
 * - the frame header is 8 bit, has a width and a height, 1, 3 or 4 components with sampling factors 1 to 4.
 *
 * Memory outside PHP's limit. The frame and the first scan tell what libjpeg will hold in its own memory: for a
 * progressive JPEG, or one whose first scan does not carry every component, the DCT coefficients of the whole
 * picture, 2 bytes a sample (6 bytes a pixel without chroma subsampling, 3 with the usual 4:2:0).
 *
 * Time. A progressive JPEG is sent as scans, and libjpeg goes over the whole picture for each one (measured:
 * 0.85 ms of CPU for each scan and megapixel; a scan can be 12 bytes). A real encoder writes about 10; a 2 MB file
 * can carry 65000. So the walk does not stop at the first scan:
 * - scan data is skipped correctly (FF 00 is a data byte, FF D0 to FF D7 are restart markers, any other FF xx is
 *   the next marker) and scans are counted: at most ImageReencoder::MAX_JPEG_SCANS for a multi-scan JPEG, exactly
 *   one for a JPEG whose first scan carries every component (libjpeg takes no second one there either);
 * - between two scans only DHT, DQT, DRI, COM, APP0 to APP15, the next scan header or the end marker;
 * - the file must reach its end marker (EOI): a JPEG cut short is refused, where GD would paint the rest grey;
 * - the decoder is given the bytes up to and including EOI, nothing that follows.
 *
 * @internal used only by ImageReencoder
 */
final class JpegStructure
{
    private const int SOS = 0xDA;

    private const int EOI = 0xD9;

    /** Baseline, extended sequential, progressive: the Huffman-coded frames libjpeg decodes. */
    private const array FRAMES = [0xC0, 0xC1, 0xC2];

    private const int PROGRESSIVE = 0xC2;

    /** DQT, DHT, DRI, COM: the other segments allowed before and between scans (APP0 to APP15 are a range). */
    private const array TABLES = [0xDB, 0xC4, 0xDD, 0xFE];

    /** In scan data: FF 00 is a stuffed data byte, FF D0 to FF D7 restart markers. Any other FF xx ends the data. */
    private const string NEXT_MARKER = '/\xFF[^\x00\xD0-\xD7]/';

    /** @throws FileRefused reason `image_unreadable` */
    public static function read(string $jpeg): ImageShape
    {
        $size = strlen($jpeg);
        if (! str_starts_with($jpeg, "\xFF\xD8")) {
            throw FileRefused::imageUnreadable();
        }

        $frame = null;
        $multiScan = false;
        $scans = 0;
        $at = 2;
        while ($at + 2 <= $size && $jpeg[$at] === "\xFF") {
            $marker = ord($jpeg[$at + 1]);
            if ($marker === self::EOI) {
                if ($frame === null || $scans === 0) {
                    break;
                }

                return self::shape(substr($jpeg, 0, $at + 2), $frame, $multiScan);
            }
            if ($at + 4 > $size) {
                break;
            }
            $length = (ord($jpeg[$at + 2]) << 8) | ord($jpeg[$at + 3]);
            if ($length < 2 || $at + 2 + $length > $size) {
                break;
            }
            $payload = substr($jpeg, $at + 4, $length - 2);

            if ($marker === self::SOS) {
                if ($frame === null) {
                    break;
                }
                $inScan = self::componentsInScan($payload, count($frame['sampling']));
                if ($scans === 0) {
                    // libjpeg decides this at the first scan, the same way: has_multiple_scans.
                    $multiScan = $frame['progressive'] || $inScan < count($frame['sampling']);
                }
                $scans++;
                if ($scans > ($multiScan ? ImageReencoder::MAX_JPEG_SCANS : 1)) {
                    break;
                }
                // Over the scan's data, to the marker after it.
                if (preg_match(self::NEXT_MARKER, $jpeg, $next, PREG_OFFSET_CAPTURE, $at + 2 + $length) !== 1) {
                    break;
                }
                $at = $next[0][1];

                continue;
            }
            if (in_array($marker, self::FRAMES, true)) {
                // One frame header, and before the first scan (a scan needs it, so a later one is a second one).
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
     * A scan header: component count, 2 bytes a component, then 3 more. Gives the count: 1 to all of the frame's.
     */
    private static function componentsInScan(string $payload, int $components): int
    {
        $inScan = $payload === '' ? 0 : ord($payload[0]);
        if ($inScan < 1 || $inScan > $components || strlen($payload) !== 4 + 2 * $inScan) {
            throw FileRefused::imageUnreadable();
        }

        return $inScan;
    }

    /**
     * @param  string  $decodable  the file up to and including its end marker
     * @param  array{progressive: bool, width: int<1, max>, height: int<1, max>, sampling: non-empty-list<array{0: int<1, 4>, 1: int<1, 4>}>}  $frame
     */
    private static function shape(string $decodable, array $frame, bool $multiScan): ImageShape
    {
        return new ImageShape(
            $frame['width'],
            $frame['height'],
            $decodable,
            count($frame['sampling']),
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
