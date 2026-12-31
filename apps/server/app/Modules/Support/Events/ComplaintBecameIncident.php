<?php

declare(strict_types=1);

namespace App\Modules\Support\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A complaint was handed over as an incident (plan-WP-15 decision 27). Admin makes the incident of it, inside this transaction: both or none.
 * Who hands it over says what kind it is and how bad, and writes what happened; the words of the complaint stay where they are.
 */
final readonly class ComplaintBecameIncident
{
    use Dispatchable;

    public function __construct(public string $complaintId, public string $byUserId, public string $kind, public string $severity, public string $words) {}
}
