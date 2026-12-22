<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * One small copy made by ImageVariants: WebP bytes, their size in pixels, and the quality they were written at
 * (80, or 60 or 40 when a size in bytes had to be met). Store the bytes with
 * `FileStore::storeGenerated($path, $copy->bytes, ImageVariants::MIME)`.
 */
final readonly class ImageVariant
{
    public function __construct(
        public string $bytes,
        public int $width,
        public int $height,
        public int $quality,
    ) {}
}
