<?php

declare(strict_types=1);

namespace App\Core\Sheets;

use RuntimeException;

/** A table that is not read. $reason is a word for our own code, never shown as it is. */
final class SheetRefused extends RuntimeException
{
    /** Neither CSV text nor an XLSX file. */
    public const string NOT_A_SHEET = 'not_a_sheet';

    /** Larger, longer or wider than we read; packed very small on purpose. */
    public const string TOO_BIG = 'too_big';

    /** An XLSX file with a document type of its own: the way to entities and to files of the server. */
    public const string HOSTILE = 'hostile';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
