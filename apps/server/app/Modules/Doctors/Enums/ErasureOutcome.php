<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Enums;

/** What became of one application that was to be erased (plan-WP-11 decision 58). */
enum ErasureOutcome: string
{
    case Erased = 'erased';
    /** Sent again, saved, moved to another day or erased already: nothing was changed. */
    case NotDue = 'not_due';
    /** It may not be erased now and is asked again. Why is told to nobody. */
    case Kept = 'kept';
}
