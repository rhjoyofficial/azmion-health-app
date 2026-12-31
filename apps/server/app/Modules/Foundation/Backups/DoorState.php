<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

/** What the deletion log outside says about this database (RestoreDoor). */
enum DoorState
{
    case Open;

    /** This database came back from a copy, and the deletions since are not repeated yet. */
    case CameBack;

    /** A file is missing or is not the one we wrote: nobody can say what else is. */
    case Broken;

    /** The place outside does not answer. A clinic that works goes on; no server starts on it. */
    case Away;

    public function isShut(): bool
    {
        return $this === self::CameBack || $this === self::Broken;
    }
}
