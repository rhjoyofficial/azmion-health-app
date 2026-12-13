<?php

declare(strict_types=1);

namespace App\Core\Auth\Defaults;

use App\Core\Auth\Contracts\StepUpGate;

/** Fail closed (plan-WP-07 decision 25): without the real gate no step-up is ever fresh. */
final class NeverFresh implements StepUpGate
{
    public function isFresh(): bool
    {
        return false;
    }
}
