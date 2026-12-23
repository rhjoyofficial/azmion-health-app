<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/** What is left of the right a data request was asked with (DataRequests::askerRight; plan-WP-08, decisions after review RW8D1). */
enum AskerRight
{
    /** The one who asked may still ask for this today. */
    case Holds;

    /** They may, but their login is locked, or they are switched off and may still come back: the request waits. */
    case Paused;

    /** They may ask no more: the request is closed. */
    case Lost;
}
