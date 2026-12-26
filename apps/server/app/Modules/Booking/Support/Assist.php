<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

/**
 * A health worker who books for a patient (FR-BKG-14, plan-WP-12 decision 4). The door is here and shut: nothing can make this
 * value. WP-24 opens it with a constructor of its own, once an assist session can be proven.
 */
final readonly class Assist
{
    private function __construct(public string $healthWorkerUserId) {}
}
