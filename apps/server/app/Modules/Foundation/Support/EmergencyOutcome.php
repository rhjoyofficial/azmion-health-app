<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

/** What the reviewer says of an emergency access (plan-WP-19 decision 23). */
enum EmergencyOutcome: string
{
    case Justified = 'justified';
    case NotJustified = 'not_justified';
    case NeedsFollowup = 'needs_followup';
}
