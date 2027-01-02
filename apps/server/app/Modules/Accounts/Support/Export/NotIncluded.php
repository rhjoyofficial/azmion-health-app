<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Export;

use App\Core\Files\Scan\ScanState;

/** What lies in a copy of the data in the place of a file the scanner has not found clean: nothing is left out in silence. */
final class NotIncluded
{
    public const string ENDING = '.not-included.txt';

    public static function text(ScanState $state): string
    {
        $key = match ($state) {
            ScanState::Refused => 'accounts_export.file_refused',
            ScanState::Unchecked => 'accounts_export.file_unchecked',
            default => 'accounts_export.file_waits',
        };

        return __($key, [], 'bn')."\n\n".__($key, [], 'en')."\n";
    }
}
