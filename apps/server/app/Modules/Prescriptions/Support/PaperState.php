<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/** What the page that checks a paper answers (plan-WP-17 decisions 32 to 34). */
enum PaperState: string
{
    case Genuine = 'genuine';
    case Replaced = 'replaced';
    case Cancelled = 'cancelled';
    case NotFound = 'not_found';
    /** It is there, but its words do not belong to its seal any more. */
    case NotConfirmed = 'not_confirmed';
}
