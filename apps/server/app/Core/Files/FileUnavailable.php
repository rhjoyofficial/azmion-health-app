<?php

declare(strict_types=1);

namespace App\Core\Files;

use RuntimeException;

/** A stored file that cannot be read: deleted, its object was changed or damaged, or the time to open it is over. */
final class FileUnavailable extends RuntimeException
{
    public static function deleted(string $fileId): self
    {
        return new self("File {$fileId} was deleted.");
    }

    /** FileStore::link() was asked for a link whose end has come (plan-WP-11 decision 14). */
    public static function ended(string $fileId): self
    {
        return new self("File {$fileId} may no longer be opened: the time for it is over.");
    }

    public static function damaged(string $fileId, string $why): self
    {
        return new self("File {$fileId} cannot be read: {$why}.");
    }
}
