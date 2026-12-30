<?php

declare(strict_types=1);

namespace App\Modules\Calls\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** The two hear each other for the first time (plan-WP-16, Interfaces: WP-19 and WP-20 listen). Dispatched after the commit. */
final class ConsultCallStarted
{
    use Dispatchable;

    public function __construct(public readonly string $consultId) {}
}
