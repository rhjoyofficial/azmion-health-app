<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Files\Models\StoredFile;

/** A page picture the server drew and stored, with its size in pixels for the page row. No row names the file yet. */
final readonly class StoredPage
{
    public function __construct(
        public StoredFile $file,
        public int $widthPx,
        public int $heightPx,
    ) {}
}
