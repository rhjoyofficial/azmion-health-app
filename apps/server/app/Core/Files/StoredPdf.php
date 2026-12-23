<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Files\Models\StoredFile;

/** What FileStore::storePdf() kept: the file, and the pages its own check counted. */
final readonly class StoredPdf
{
    public function __construct(public StoredFile $file, public int $pages) {}
}
