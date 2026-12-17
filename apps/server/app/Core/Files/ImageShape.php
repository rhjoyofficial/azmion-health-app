<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What ImageReencoder knows about a picture before the decoder sees it, read strictly by JpegStructure or
 * PngStructure: the size the decoder will allocate for, what the decoder will hold outside PHP's memory_limit,
 * and the bytes the decoder is given.
 *
 * @internal used only by ImageReencoder
 */
final readonly class ImageShape
{
    /**
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     * @param  string  $decodable  the bytes handed to the decoder (a PNG: only the chunks a picture needs)
     * @param  int  $components  colour components of a JPEG (1 grey, 3 colour, 4 CMYK); 0 for a PNG
     * @param  bool  $multiScan  a JPEG the decoder cannot decode row by row (progressive, or a scan per component)
     * @param  int  $nativeBytes  what the decoder will hold in its own memory, outside PHP's memory_limit
     * @param  int<1, 8>  $orientation  the EXIF orientation of a JPEG, read by JpegStructure; 1 (upright) for a PNG
     * @param  int  $pixelBytes  what the pixel stream of a PNG must inflate to (every row with its filter byte); 0 for a JPEG
     */
    public function __construct(
        public int $width,
        public int $height,
        public string $decodable,
        public int $components = 0,
        public bool $multiScan = false,
        public int $nativeBytes = 0,
        public int $orientation = 1,
        public int $pixelBytes = 0,
    ) {}
}
