<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

/** The three times of a call that are fixed in code, because no-shows depend on them (plan-WP-16 decision 42). */
final class CallClock
{
    /** LookAtRoomsJob runs so often. */
    public const int LOOK_SECONDS = 15;

    /** More between two good looks is a hole: whoever was not seen in it is not judged (decision 11). */
    public const int HOLE_SECONDS = 60;

    /** After so many tries nobody answered the page tells the doctor to end (decision 16). */
    public const int TRIES_TO_CALL = 3;
}
