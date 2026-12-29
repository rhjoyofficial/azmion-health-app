<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

/**
 * Pictures and hostile files for the upload tests of the vault (plan-WP-18 decision 55). Everything is drawn or put
 * together here: no real document and no downloaded sample is ever committed.
 */
final class UploadPictures
{
    /** Words a lab report is full of; the page is drawn from them in a fixed order. */
    private const array REPORT_WORDS = [
        'Haemoglobin', '13.5', 'g/dL', '(12.0-16.0)', 'Serum creatinine', '0.92', 'mg/dL', 'ESR 1st hour', 'WBC 8,400 /cmm',
        'Neutrophil 62%', 'H', 'L', 'Platelet 245,000', 'TSH 2.10 uIU/mL',
    ];

    /**
     * An A4 lab report as a phone sees it: about 74 lines of small print from edge to edge, with the grain of a camera. The
     * densest page we expect, so what fits the target here fits it for a real one. Always the same bytes.
     */
    public static function report(int $longEdge = 2000, int $quality = 85, int $grain = 4): string
    {
        $page = imagecreatetruecolor(1000, 1414);
        imagefilledrectangle($page, 0, 0, 999, 1413, 0xFAFAF7);
        for ($line = 0, $word = 0; $line < 74; $line++) {
            $text = '';
            while (strlen($text) < 112) {
                $text .= self::REPORT_WORDS[$word++ * 5 % count(self::REPORT_WORDS)].'  ';
            }
            imagestring($page, 5, 45, 40 + $line * 18, substr($text, 0, 112), 0x191923);
        }
        $width = (int) round($longEdge / 1.414);
        $photo = imagecreatetruecolor($width, $longEdge);
        imagecopyresampled($photo, $page, 0, 0, 0, 0, $width, $longEdge, 1000, 1414);
        self::addGrain($photo, $grain);

        return self::jpegOf($photo, $quality);
    }

    /** One colour: a large picture in a small file. */
    public static function plainJpeg(int $width, int $height): string
    {
        // A palette canvas: one byte a pixel, so 25 megapixels cost 25 MB and not 100.
        $image = imagecreate($width, $height);
        imagecolorallocate($image, 0xCC, 0xDD, 0xEE);

        return self::jpegOf($image, 75);
    }

    public static function plainPng(int $width, int $height): string
    {
        $image = imagecreate($width, $height);
        imagecolorallocate($image, 0xCC, 0xDD, 0xEE);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** Pure noise: the picture that shrinks worst. */
    public static function noise(int $width, int $height, int $quality = 85): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::addGrain($image, 100);

        return self::jpegOf($image, $quality);
    }

    /** The JPEG with this text in a comment right after its first two bytes. */
    public static function withComment(string $jpeg, string $text): string
    {
        return substr($jpeg, 0, 2)."\xFF\xFE".pack('n', strlen($text) + 2).$text.substr($jpeg, 2);
    }

    /** A photo of about this many bytes, as a phone sends it when nothing made it small. */
    public static function heavyJpeg(int $bytes): string
    {
        $jpeg = self::plainJpeg(4000, 3000);
        $segment = "\xFF\xFE".pack('n', 65_002).str_repeat('x', 65_000);

        return substr($jpeg, 0, 2).str_repeat($segment, intdiv($bytes, strlen($segment)) + 1).substr($jpeg, 2);
    }

    /** In two parts, so that no virus scanner takes this source file away from a developer. */
    public static function eicar(): string
    {
        return 'X5O!P%@AP[4\PZX54(P^)7CC)7}$'.'EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
    }

    /** A PNG with a red part on the left that is fully see-through, and a dark part on the right that is solid. */
    public static function seeThrough(int $width = 1000, int $height = 800): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height - 1, (int) imagecolorallocatealpha($image, 200, 10, 10, 127));
        imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, $height - 1, (int) imagecolorallocatealpha($image, 20, 20, 20, 0));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** What the browser sends: the bytes under a name that says nothing about them. */
    public static function upload(string $bytes, string $name = 'photo.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private static function addGrain(\GdImage $image, int $percent): void
    {
        // One tile laid over the picture: a random pixel each would take seconds. Seeded, so every run draws the same.
        mt_srand(18);
        $tile = imagecreatetruecolor(256, 256);
        for ($y = 0; $y < 256; $y++) {
            for ($x = 0; $x < 256; $x++) {
                imagesetpixel($tile, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        mt_srand();
        for ($y = 0; $y < imagesy($image); $y += 256) {
            for ($x = 0; $x < imagesx($image); $x += 256) {
                imagecopymerge($image, $tile, $x, $y, 0, 0, 256, 256, $percent);
            }
        }
    }

    private static function jpegOf(\GdImage $image, int $quality): string
    {
        ob_start();
        imagejpeg($image, null, $quality);

        return (string) ob_get_clean();
    }
}
