<?php

declare(strict_types=1);

namespace App\Modules\Calls\Enums;

/** What a sealed piece of a recording is opened for (plan-WP-16, Interfaces). Kept is not the same as listened to: each has a consent of its own (CR-07). */
enum OpenFor: string
{
    /** To put a copy together for somebody who may watch; who watches is asked and written down by the page. */
    case Replay = 'replay';

    /** To put it together for the quality review. */
    case Review = 'review';

    /** The machine writes down what was said (WP-20b). */
    case Transcript = 'transcript';
}
