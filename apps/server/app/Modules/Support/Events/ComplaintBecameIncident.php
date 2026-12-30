<?php

declare(strict_types=1);

namespace App\Modules\Support\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A complaint was handed over as an incident (plan-WP-15 decision 27). WP-24 makes the incident of it. */
final readonly class ComplaintBecameIncident implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $complaintId) {}
}
