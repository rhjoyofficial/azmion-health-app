<?php

declare(strict_types=1);

namespace App\Core\Files;

use RuntimeException;

/** A stored file that cannot be read: deleted, or its object was changed or damaged. */
final class FileUnavailable extends RuntimeException
{
    public static function deleted(string $fileId): self
    {
        return new self("File {$fileId} was deleted.");
    }

    public static function damaged(string $fileId, string $why): self
    {
        return new self("File {$fileId} cannot be read: {$why}.");
    }
}
