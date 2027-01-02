<?php

declare(strict_types=1);

namespace App\Core\Files\Scan;

/** What the scanner says about a stored file (`files.scan_state`, plan-WP-25 decision 25). Only the first and the third are handed out. */
enum ScanState: string
{
    /** We made it, or drew it again from its pixels; or it is never given to anybody. For good. */
    case NotNeeded = 'not_needed';

    /** Kept as it came, and nobody has looked yet, or the last look is too old. */
    case Waiting = 'waiting';
    case Clean = 'clean';

    /** Something was found, or it cannot be looked through (a bomb). For good: it is deleted after uploads.refused_keep_days. */
    case Refused = 'refused';

    public function mayLeave(): bool
    {
        return $this === self::NotNeeded || $this === self::Clean;
    }

    /** What a page says instead of a link: `waiting` or `refused`; null = nothing stands in the way. */
    public function word(): ?string
    {
        return $this->mayLeave() ? null : $this->value;
    }
}
