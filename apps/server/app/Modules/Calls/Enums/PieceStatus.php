<?php

declare(strict_types=1);

namespace App\Modules\Calls\Enums;

/** `recording_tracks.status` (plan-WP-16, "States"): from the wish to the sealed file, forward only. The database holds the steps. */
enum PieceStatus: string
{
    /** Written before the recorder is asked, so none is forgotten. */
    case Asked = 'asked';
    /** The recorder writes. */
    case Active = 'active';
    /** It writes no more; its clear file is on the way, or lies in `intake`. */
    case Sealing = 'sealing';
    /** Sealed, read back once, and nothing in clear is left. */
    case Complete = 'complete';
    case Failed = 'failed';
    case Deleted = 'deleted';

    /** @return list<string> the recorder is at work, or should be */
    public static function open(): array
    {
        return [self::Asked->value, self::Active->value];
    }

    /** @return list<string> nothing final is known yet */
    public static function unfinished(): array
    {
        return [self::Asked->value, self::Active->value, self::Sealing->value];
    }
}
