<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What ImageReencoder gives back: the new bytes (pixels only), their type (the type that came in), and the size
 * after any downscale and after the picture was turned upright. Store the bytes with
 * `FileStore::storeGenerated($path, $image->bytes, $image->mime)`; never store what was uploaded.
 */
final readonly class ReencodedImage
{
    public function __construct(
        public string $bytes,
        public string $mime,
        public int $width,
        public int $height,
    ) {}
}
