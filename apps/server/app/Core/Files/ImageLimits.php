<?php

declare(strict_types=1);

namespace App\Core\Files;

use InvalidArgumentException;

/**
 * What a caller accepts from ImageReencoder: the real types, the smallest side, the largest side, and whether an
 * image above the largest side is scaled down to it or refused. The sizes are checked on the numbers in the file's
 * header, before anything is decoded.
 *
 *   new ImageLimits(types: ['image/png'], minSide: 128, maxSide: 2048)   a logo: PNG only, never scaled
 *   new ImageLimits(downscale: true)                                     a photo: JPEG or PNG, shrunk to 4096
 */
final readonly class ImageLimits
{
    /** The types the re-encoder reads and writes. */
    public const array TYPES = ['image/jpeg', 'image/png'];

    /**
     * @param  list<string>  $types  allowed real types, from ImageLimits::TYPES
     * @param  int  $minSide  each side must be at least this many pixels
     * @param  int  $maxSide  the long side may be at most this many pixels (never above ImageReencoder::MAX_SIDE)
     * @param  bool  $downscale  true: an image above $maxSide is scaled down to it; false: it is refused
     */
    public function __construct(
        public array $types = self::TYPES,
        public int $minSide = 1,
        public int $maxSide = ImageReencoder::MAX_SIDE,
        public bool $downscale = false,
    ) {
        if ($types === [] || array_diff($types, self::TYPES) !== []) {
            throw new InvalidArgumentException('ImageLimits: types must be one or both of '.implode(', ', self::TYPES).'.');
        }
        if ($minSide < 1 || $minSide > $maxSide) {
            throw new InvalidArgumentException("ImageLimits: minSide must be between 1 and maxSide, got {$minSide} (maxSide {$maxSide}).");
        }
        if ($maxSide > ImageReencoder::MAX_SIDE) {
            throw new InvalidArgumentException('ImageLimits: maxSide cannot pass the cap of '.ImageReencoder::MAX_SIDE." px, got {$maxSide}.");
        }
    }
}
