<?php

declare(strict_types=1);

namespace App\Core\Documents;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use InvalidArgumentException;

/** A QR code as one drawn shape, for a page to print and for a page without a script: black squares on white, with the quiet edge around. */
final readonly class QrDrawing
{
    /** The empty edge that a scanner needs, in squares (ISO/IEC 18004). */
    private const int EDGE = 4;

    /** @param  string  $path  the black squares, as the `d` of one SVG path */
    private function __construct(public int $size, public string $path) {}

    /** Error correction M: a fold or a stamp may hide about 15 of 100 squares. */
    public static function of(string $text): self
    {
        // Only plain signs: a sign of another alphabet would put a mark before the text that some scanners cannot read.
        if (preg_match('/\A[\x21-\x7e]{1,300}\z/', $text) !== 1) {
            throw new InvalidArgumentException('a QR code of ours holds an address in plain signs');
        }
        $squares = Encoder::encode($text, ErrorCorrectionLevel::M())->getMatrix();
        $width = $squares->getWidth();
        $path = '';
        for ($y = 0; $y < $width; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $from = $x;
                while ($x < $width && $squares->get($x, $y) === 1) {
                    $x++;
                }
                if ($x > $from) {
                    $path .= sprintf('M%d %dh%dv1h-%dz', $from + self::EDGE, $y + self::EDGE, $x - $from, $x - $from);
                }
            }
        }

        return new self($width + 2 * self::EDGE, $path);
    }
}
