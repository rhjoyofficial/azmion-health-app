<?php

declare(strict_types=1);

namespace App\Modules\Calls\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** The consult has `ended_at`: no room of it opens any more (plan-WP-16 decision 18). Dispatched after the commit. */
final class ConsultCallEnded
{
    use Dispatchable;

    public function __construct(public readonly string $consultId) {}
}
